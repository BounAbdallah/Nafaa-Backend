<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index composites pour les requêtes les plus fréquentes :
 * listes et statistiques filtrées par espace (tenant) puis par date/statut.
 * N'ajoute que des index : aucune donnée n'est modifiée.
 */
return new class extends Migration
{
    private array $indexes = [
        'orders'          => [['tenant_id', 'created_at'], ['tenant_id', 'status']],
        'expenses'        => [['tenant_id', 'expense_date']],
        'customers'       => [['tenant_id', 'name']],
        'purchase_orders' => [['tenant_id', 'created_at']],
        'productions'     => [['tenant_id', 'status']],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $table => $sets) {
            if (!Schema::hasTable($table)) continue;
            foreach ($sets as $columns) {
                if (Schema::hasIndex($table, $columns)) continue;
                Schema::table($table, fn (Blueprint $t) => $t->index($columns, $this->name($table, $columns)));
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $table => $sets) {
            if (!Schema::hasTable($table)) continue;
            foreach ($sets as $columns) {
                $name = $this->name($table, $columns);
                if (!Schema::hasIndex($table, $name)) continue;

                // MySQL a pu réutiliser cet index pour la clé étrangère (tenant_id) :
                // on recrée un index simple avant de le supprimer si aucun autre ne la couvre.
                $covered = collect(Schema::getIndexes($table))
                    ->contains(fn ($i) => $i['name'] !== $name && ($i['columns'][0] ?? null) === $columns[0]);
                if (!$covered) {
                    Schema::table($table, fn (Blueprint $t) => $t->index([$columns[0]]));
                }

                Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
            }
        }
    }

    private function name(string $table, array $columns): string
    {
        return 'perf_' . $table . '_' . implode('_', $columns) . '_idx';
    }
};
