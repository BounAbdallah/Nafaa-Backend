<?php

namespace App\Services\Ai\Tools;

/**
 * Enveloppe un outil IA et vérifie les permissions du membre connecté avant
 * de l'exécuter (SEC-005). Sans cela, l'assistant permettait à un lecteur ou
 * à un employé de créer des produits, des dépenses ou des mouvements de stock
 * qu'il ne peut pas créer depuis l'interface.
 */
class PermissionGuardedTool implements AiTool
{
    /**
     * @param  array{0: string, 1: string}|null  $permission  [module, action] exigés (null = réservé à l'admin)
     */
    public function __construct(
        private readonly AiTool $inner,
        private readonly ?array $permission,
    ) {}

    public function name(): string
    {
        return $this->inner->name();
    }

    public function schema(): array
    {
        return $this->inner->schema();
    }

    public function execute(array $args): array
    {
        if (! self::allowed(auth()->user(), $this->permission)) {
            return [
                'ok'    => false,
                'error' => "Vous n'avez pas la permission d'effectuer cette action.",
            ];
        }

        return $this->inner->execute($args);
    }

    /** @param  array{0: string, 1: string}|null  $permission */
    public static function allowed($user, ?array $permission): bool
    {
        if (! $user) {
            return false;
        }

        if ($permission === null) {
            return $user->isTenantAdmin();
        }

        return $user->canDo($permission[0], $permission[1]);
    }
}
