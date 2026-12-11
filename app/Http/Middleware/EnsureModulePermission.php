<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applique la permission de module du membre (User::canDo) au niveau de la route (SEC-013).
 *
 * Usage : ->middleware('module:suppliers')        lecture (GET/HEAD) => view
 *         ->middleware('module:products,edit')    action précise, quelle que soit la méthode
 *
 * Sans action précisée, seules les lectures sont contrôlées ici : les écritures
 * gardent leurs contrôles create/edit/delete dans les contrôleurs.
 */
class EnsureModulePermission
{
    public function handle(Request $request, Closure $next, string $module, ?string $action = null): Response
    {
        $user = $request->user();

        if ($action === null) {
            if (! $request->isMethodSafe()) {
                return $next($request);
            }
            $action = 'view';
        }

        if (! $user || ! $user->canDo($module, $action)) {
            return response()->json([
                'success' => false,
                'message' => 'Permission refusée.',
                'errors'  => ['permission' => ["Vous n'avez pas la permission d'accéder à ce module."]],
            ], 403);
        }

        return $next($request);
    }
}
