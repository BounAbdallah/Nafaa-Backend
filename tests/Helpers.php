<?php

// Helpers partagés entre les tests Feature (chargés par tests/Pest.php)

use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;

function prodTenant(): Tenant
{
    return Tenant::create([
        'name'         => 'Boulangerie Test',
        'slug'         => 'boulangerie-' . uniqid(),
        'industry'     => 'alimentaire',
        'profile_type' => 'manufacturer',
        'plan'         => 'demarrage',
        'is_active'    => true,
    ]);
}

function prodOwner(Tenant $tenant): User
{
    $user = User::factory()->create(['tenant_id' => $tenant->id]);
    $tenant->update(['owner_id' => $user->id]);
    \Spatie\Permission\Models\Role::findOrCreate('admin', 'sanctum');
    $user->assignRole('admin');
    return $user;
}

function prodProduct(Tenant $tenant, array $attrs): Product
{
    return Product::create(array_merge([
        'tenant_id'     => $tenant->id,
        'type'          => 'product',
        'unit'          => 'pièce',
        'selling_price' => 0,
        'cost_price'    => 0,
    ], $attrs));
}
