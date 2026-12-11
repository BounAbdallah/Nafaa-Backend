<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PushSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PushSubscriptionController extends Controller
{
    /** Return the VAPID public key for the browser to use when subscribing. */
    public function vapidKey(): JsonResponse
    {
        return response()->json([
            'public_key' => config('app.vapid_public_key'),
        ]);
    }

    /** Store or update a push subscription for the current user. */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            // SEC-020 : seuls les services push des navigateurs sont acceptés,
            // sinon le serveur enverrait des requêtes vers n'importe quelle adresse.
            'endpoint'         => ['required', 'string', 'url', 'max:1000', function ($attr, $value, $fail) {
                if (! self::isAllowedPushEndpoint($value)) {
                    $fail('Service de notification non reconnu.');
                }
            }],
            'keys.p256dh'      => 'required|string',
            'keys.auth'        => 'required|string',
            'content_encoding' => 'nullable|string',
        ]);

        PushSubscription::updateOrCreate(
            ['endpoint' => $request->endpoint],
            [
                'user_id'          => $request->user()->id,
                'public_key'       => $request->input('keys.p256dh'),
                'auth_token'       => $request->input('keys.auth'),
                'content_encoding' => $request->input('content_encoding', 'aesgcm'),
            ]
        );

        return response()->json(['success' => true]);
    }

    /** Remove a subscription (user unsubscribed from the browser). */
    public function destroy(Request $request): JsonResponse
    {
        $request->validate(['endpoint' => 'required|string']);

        PushSubscription::where('user_id', $request->user()->id)
            ->where('endpoint', $request->endpoint)
            ->delete();

        return response()->json(['success' => true]);
    }

    /** Check if current user has an active push subscription. */
    public function status(Request $request): JsonResponse
    {
        $endpoint = $request->query('endpoint');

        $active = $endpoint
            ? PushSubscription::where('user_id', $request->user()->id)
                ->where('endpoint', $endpoint)
                ->exists()
            : PushSubscription::where('user_id', $request->user()->id)->exists();

        return response()->json(['active' => $active]);
    }

    /** Services push des navigateurs (Chrome/Edge/Android, Firefox, Safari, Windows). */
    private const PUSH_HOSTS = [
        'fcm.googleapis.com',
        'android.googleapis.com',
        'updates.push.services.mozilla.com',
        'web.push.apple.com',
    ];

    public static function isAllowedPushEndpoint(string $url): bool
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['port'])) {
            return false;
        }

        $host = strtolower($parts['host']);

        return in_array($host, self::PUSH_HOSTS, true)
            || str_ends_with($host, '.push.apple.com')
            || str_ends_with($host, '.notify.windows.com');
    }
}
