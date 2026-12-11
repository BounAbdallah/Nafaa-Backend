<?php

namespace App\Services\Team;

use App\Models\ActivityLog;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\TeamInvitationNotification;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TeamService
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
    ) {}

    public function listMembers(Tenant $tenant): \Illuminate\Database\Eloquent\Collection
    {
        return User::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->with('roles')
            ->latest()
            ->get();
    }

    public function invite(Tenant $tenant, array $data, User $invitedBy): array
    {
        $existing = $this->userRepository->findByEmail($data['email']);

        if ($existing && $existing->tenant_id === $tenant->id) {
            throw ValidationException::withMessages([
                'email' => ['Cet utilisateur fait déjà partie de votre équipe.'],
            ]);
        }

        if ($existing && $existing->tenant_id !== null) {
            throw ValidationException::withMessages([
                'email' => ['Cet utilisateur appartient déjà à un autre espace de travail.'],
            ]);
        }

        // Un compte plateforme (super admin, admin pays, ambassadeur) n'a pas d'espace :
        // le rattacher à un espace lui retirerait ses rôles via syncRoles (SEC-002).
        if ($existing && $existing->roles()->exists()) {
            throw ValidationException::withMessages([
                'email' => ['Cet utilisateur ne peut pas être invité dans un espace de travail.'],
            ]);
        }

        $tempPassword = $existing ? null : Str::password(12);

        if ($existing) {
            // Rattacher l'utilisateur existant à ce tenant
            $existing->update(['tenant_id' => $tenant->id, 'is_active' => true]);
            $user = $existing;
        } else {
            // Créer un nouveau compte
            $user = $this->userRepository->create([
                'name'              => $data['name'],
                'email'             => $data['email'],
                'password'          => Hash::make($tempPassword),
                'tenant_id'         => $tenant->id,
                'email_verified_at' => now(),
                'is_active'         => true,
                'locale'            => 'fr',
            ]);
        }

        $role = $data['role'] ?? 'employee';

        // Appliquer les permissions par défaut selon le rôle
        if ($role === 'comptable') {
            \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'comptable', 'guard_name' => 'sanctum']);
            $user->update(['module_permissions' => User::comptablePermissions()]);
        } elseif ($role === 'employee' && empty($user->module_permissions)) {
            $user->update(['module_permissions' => User::defaultEmployeePermissions()]);
        } elseif ($role === 'viewer') {
            $user->update(['module_permissions' => User::viewerPermissions()]);
        }

        $user->syncRoles([$role]);

        ActivityLog::record(
            tenantId:   $tenant->id,
            action:     'user.invited',
            userId:     $invitedBy->id,
            subject:    $user,
            properties: ['role' => $role, 'is_new' => !$existing],
        );

        try {
            $user->notify(new TeamInvitationNotification($tenant, $invitedBy->name, $tempPassword));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('TeamInvitation mail failed', [
                'user_email' => $user->email,
                'error'      => $e->getMessage(),
            ]);
        }

        return ['user' => $user->fresh('roles'), 'temp_password' => $tempPassword];
    }

    public function updateRole(Tenant $tenant, User $user, string $role, User $updatedBy): User
    {
        if ($user->tenant_id !== $tenant->id) {
            throw ValidationException::withMessages([
                'user' => ['Cet utilisateur n\'appartient pas à votre espace.'],
            ]);
        }

        if ($user->id === $updatedBy->id) {
            throw ValidationException::withMessages([
                'user' => ['Vous ne pouvez pas modifier votre propre rôle.'],
            ]);
        }

        if ((int) $tenant->owner_id === (int) $user->id && $role !== 'admin') {
            throw ValidationException::withMessages([
                'user' => ['Le propriétaire de l\'espace doit rester administrateur.'],
            ]);
        }

        $oldRole = $user->getRoleNames()->first();
        $user->syncRoles([$role]);

        // Les droits changent : permissions par défaut du nouveau rôle,
        // et fermeture des sessions ouvertes avec l'ancien rôle
        if ($oldRole !== $role) {
            $defaults = match ($role) {
                'comptable' => User::comptablePermissions(),
                'viewer'    => User::viewerPermissions(),
                'employee'  => User::defaultEmployeePermissions(),
                default     => null,
            };
            $user->update(['module_permissions' => $defaults]);
            $user->tokens()->delete();
        }

        ActivityLog::record(
            tenantId:   $tenant->id,
            action:     'user.role_changed',
            userId:     $updatedBy->id,
            subject:    $user,
            properties: ['from' => $oldRole, 'to' => $role],
        );

        return $user->fresh('roles');
    }

    public function removeMember(Tenant $tenant, User $user, User $removedBy): void
    {
        if ($user->tenant_id !== $tenant->id) {
            throw ValidationException::withMessages([
                'user' => ['Cet utilisateur n\'appartient pas à votre espace.'],
            ]);
        }

        if ($user->id === $removedBy->id) {
            throw ValidationException::withMessages([
                'user' => ['Vous ne pouvez pas vous retirer vous-même.'],
            ]);
        }

        if ((int) $tenant->owner_id === (int) $user->id) {
            throw ValidationException::withMessages([
                'user' => ['Le propriétaire de l\'espace ne peut pas être retiré.'],
            ]);
        }

        $user->update(['tenant_id' => null]);
        $user->syncRoles([]);
        $user->tokens()->delete();

        ActivityLog::record(
            tenantId:   $tenant->id,
            action:     'user.removed',
            userId:     $removedBy->id,
            subject:    $user,
            properties: ['name' => $user->name, 'email' => $user->email],
        );
    }

    public function getActivityLogs(Tenant $tenant, int $limit = 20, ?int $userId = null): \Illuminate\Database\Eloquent\Collection
    {
        return ActivityLog::where('tenant_id', $tenant->id)
            ->when($userId, fn($q) => $q->where('user_id', $userId))
            ->with('user')
            ->latest()
            ->limit($limit)
            ->get();
    }
}
