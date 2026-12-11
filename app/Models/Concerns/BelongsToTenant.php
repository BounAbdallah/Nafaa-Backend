<?php

namespace App\Models\Concerns;

use App\Scopes\TenantScope;

/**
 * Isolation automatique par espace (SEC-022) : toute requête Eloquent d'un membre
 * connecté est filtrée sur son tenant_id, en plus des filtres explicites des
 * contrôleurs. Un oubli de where('tenant_id') ne suffit plus à exposer les
 * données d'un autre espace. Sans utilisateur connecté (commandes, files) ou pour
 * un compte plateforme (tenant_id null), aucun filtre n'est ajouté.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope());
    }
}
