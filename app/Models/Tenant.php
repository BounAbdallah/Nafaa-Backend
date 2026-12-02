<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tenant extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'slug',
        'industry',
        'profile_type',
        'plan',
        'plan_expires_at',
        'is_active',
        'logo',
        'settings',
        'stripe_id',
        'pm_type',
        'pm_last_four',
        'trial_ends_at',
        'owner_id',
        'pack_id',
        'custom_price',
        'ambassador_id',
        'referral_code_used',
        'default_vat_rate',
        'vat_number',
    ];

    protected $casts = [
        'settings'         => 'array',
        'is_active'        => 'boolean',
        'plan_expires_at'  => 'datetime',
        'trial_ends_at'    => 'datetime',
        'custom_price'     => 'decimal:2',
        'default_vat_rate' => 'float',
    ];

    protected $hidden = [
        'stripe_id',
    ];

    // Profile types
    const PROFILE_MANUFACTURER = 'manufacturer';
    const PROFILE_RESELLER     = 'reseller';
    const PROFILE_WHOLESALER   = 'wholesaler';
    const PROFILE_SERVICE      = 'service_provider';

    // Plans
    const PLAN_DEMARRAGE  = 'demarrage';
    const PLAN_PRO        = 'pro';
    const PLAN_BUSINESS   = 'business';
    const PLAN_ENTREPRISE = 'entreprise';

    // Industries for Francophone Africa
    const INDUSTRIES = [
        'agriculture'   => 'Agriculture & Agroalimentaire',
        'commerce'      => 'Commerce & Distribution',
        'construction'  => 'Construction & BTP',
        'education'     => 'Éducation & Formation',
        'energie'       => 'Énergie & Environnement',
        'finance'       => 'Finance & Assurance',
        'health'        => 'Santé & Pharmacie',
        'hospitality'   => 'Hôtellerie & Restauration',
        'ict'           => 'Technologie & Numérique',
        'manufacturing' => 'Industrie & Fabrication',
        'media'         => 'Médias & Communication',
        'real_estate'   => 'Immobilier',
        'retail'        => 'Commerce de détail',
        'services'      => 'Services aux entreprises',
        'transport'     => 'Transport & Logistique',
        'other'         => 'Autre',
    ];

    public function pack(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Pack::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function payments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function isOnTrial(): bool
    {
        return $this->trial_ends_at && $this->trial_ends_at->isFuture();
    }

    /**
     * Modules auxquels l'espace a droit.
     *  - Activation manuelle du Super Admin (settings.modules_override) : prioritaire.
     *  - Sinon les modules du pack, lus en direct : modifier un pack s'applique
     *    tout de suite à tous ses abonnés.
     *  - Sans pack : ancien réglage enregistré s'il existe.
     * null = aucune restriction connue (ni pack ni réglage).
     */
    public function effectiveModules(): ?array
    {
        $settings = $this->settings ?? [];
        $explicit = $settings['enabled_modules'] ?? null;

        if (! empty($settings['modules_override']) && is_array($explicit)) {
            return array_values($explicit);
        }

        $pack = $this->currentPack();
        if ($pack && is_array($pack->features) && $pack->features !== []) {
            return array_values($pack->features);
        }

        return is_array($explicit) ? array_values($explicit) : null;
    }

    /**
     * Fonctionnalités optionnelles (credit, accounting) dont dispose l'espace.
     * Même logique que les modules : activation manuelle > pack > ancien réglage.
     */
    public function effectiveFeatures(): array
    {
        $settings = $this->settings ?? [];
        $explicit = $settings['features'] ?? null;

        if (! empty($settings['features_override']) && is_array($explicit)) {
            return array_values($explicit);
        }

        $pack = $this->currentPack();
        if ($pack) {
            // Les options peuvent être cochées dans les modules du pack ou dans ses addons
            $fromModules = array_intersect(self::OPTIONAL_FEATURES, is_array($pack->features) ? $pack->features : []);

            return array_values(array_unique(array_merge(
                is_array($pack->addons) ? $pack->addons : [],
                $fromModules
            )));
        }

        return is_array($explicit) ? array_values($explicit) : [];
    }

    /** Fonctionnalités optionnelles (hors modules de navigation). */
    public const OPTIONAL_FEATURES = ['credit', 'accounting'];

    /**
     * L'espace dispose-t-il d'une fonctionnalité optionnelle (ex: 'credit') ?
     */
    public function hasFeature(string $key): bool
    {
        return in_array($key, $this->effectiveFeatures(), true);
    }

    /**
     * Retire les activations manuelles : le pack redevient la référence.
     */
    public static function withoutOverrides(array $settings): array
    {
        unset($settings['modules_override'], $settings['features_override']);

        return $settings;
    }

    private function currentPack(): ?Pack
    {
        if (! $this->pack_id) {
            return null;
        }
        $this->loadMissing('pack');

        return $this->pack;
    }

    /**
     * Prix mensuel effectif de l'abonnement :
     * prix personnalisé (remise manuelle) s'il est défini, sinon prix du pack.
     */
    public function getEffectivePrice(): float
    {
        if ($this->custom_price !== null) {
            return (float) $this->custom_price;
        }

        if (!$this->pack) {
            return 0.0;
        }

        // Prix localisé selon le pays de l'espace (settings->country)
        $this->pack->loadMissing('countryPrices');

        return $this->pack->priceFor($this->settings['country'] ?? null)['price'];
    }

    public function hasActivePlan(): bool
    {
        if ($this->plan === self::PLAN_DEMARRAGE) {
            return true;
        }

        return $this->plan_expires_at && $this->plan_expires_at->isFuture();
    }

    public function getPlanLimits(): array
    {
        if ($this->pack && is_array($this->pack->limits)) {
            return $this->pack->limits;
        }

        return match ($this->plan) {
            self::PLAN_DEMARRAGE  => ['users' => 2,  'products' => 50,   'storage_gb' => 1],
            self::PLAN_PRO        => ['users' => 10, 'products' => 500,  'storage_gb' => 10],
            self::PLAN_BUSINESS   => ['users' => 50, 'products' => 5000, 'storage_gb' => 50],
            self::PLAN_ENTREPRISE => ['users' => -1, 'products' => -1,   'storage_gb' => 500],
            default               => ['users' => 2,  'products' => 50,   'storage_gb' => 1],
        };
    }
}
