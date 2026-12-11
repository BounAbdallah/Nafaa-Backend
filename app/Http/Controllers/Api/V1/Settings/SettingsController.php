<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\TenantResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SettingsController extends Controller
{
    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'name'             => 'required|string|max:255',
            'email'            => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'current_password' => 'nullable|string',
            'password'         => 'nullable|string|min:8|confirmed',
        ]);

        // SEC-015 : changer l'e-mail ou le mot de passe exige le mot de passe actuel,
        // sinon un jeton volé suffirait à s'approprier le compte (e-mail puis réinitialisation).
        $emailChanged = strcasecmp($data['email'], $user->email) !== 0;
        if ($emailChanged || !empty($data['password'])) {
            if (empty($data['current_password']) || !Hash::check($data['current_password'], $user->password)) {
                throw ValidationException::withMessages([
                    'current_password' => ['Le mot de passe actuel est incorrect.'],
                ]);
            }
        }

        if (!empty($data['password'])) {
            $user->password = Hash::make($data['password']);
        }

        $user->name = $data['name'];
        $user->email = $data['email'];
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Profil mis à jour avec succès.',
            'user'    => $user->fresh(),
        ]);
    }

    public function updateTenant(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenant = $user->tenant;

        if (!$tenant || !$user->hasRole('admin')) {
            return response()->json([
                'success' => false,
                'message' => 'Vous n\'avez pas les droits pour modifier cet espace.',
            ], 403);
        }

        $data = $request->validate([
            'name'             => 'required|string|max:255',
            'industry'         => 'required|string|max:100',
            'logo'             => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'ninea'            => 'nullable|string|max:100',
            'rc'               => 'nullable|string|max:100',
            'address'          => 'nullable|string|max:255',
            'phone'            => 'nullable|string|max:50',
            'email'            => 'nullable|email|max:255',
            'country'          => 'nullable|string|max:10',
            'currency'         => 'nullable|string|max:10',
            'default_vat_rate' => 'nullable|numeric|min:0|max:100',
            'vat_number'       => 'nullable|string|max:100',
        ]);

        if ($request->hasFile('logo')) {
            if ($tenant->logo) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($tenant->logo);
            }
            $path = $request->file('logo')->store('tenants', 'public');
            $tenant->logo = $path;
        }

        $tenant->name = $data['name'];
        $tenant->industry = $data['industry'];
        $tenant->default_vat_rate = $data['default_vat_rate'] ?? 0;
        $tenant->vat_number = $data['vat_number'] ?? null;

        $settings = $tenant->settings ?? [];
        $settings['ninea']    = $data['ninea']    ?? null;
        $settings['rc']       = $data['rc']       ?? null;
        $settings['address']  = $data['address']  ?? null;
        $settings['phone']    = $data['phone']    ?? null;
        $settings['email']    = $data['email']    ?? null;
        // SEC-016 : le pays définit le prix du pack et le périmètre de l'admin pays ;
        // une fois renseigné, seule la plateforme peut le changer.
        if (empty($settings['country'])) {
            $settings['country'] = $data['country'] ?? null;
        }
        $settings['currency'] = $data['currency'] ?? null;
        $tenant->settings = $settings;

        $tenant->save();

        // Recharge avec les relations pour que le frontend ait un tenant complet
        $fresh = $tenant->fresh()->load('pack');

        return response()->json([
            'success' => true,
            'message' => 'Paramètres de l\'espace mis à jour.',
            'tenant'  => new TenantResource($fresh),
        ]);
    }
}
