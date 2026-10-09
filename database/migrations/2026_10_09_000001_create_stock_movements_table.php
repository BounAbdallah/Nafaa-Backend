<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Historique des mouvements de stock (journal) : chaque entrée/sortie
     * est tracée avec le stock avant/après et sa source (OF, vente, achat…).
     */
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->onDelete('cascade');
            $table->foreignId('product_id')->constrained('products')->onDelete('cascade');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            // production_out, production_in, sale, sale_cancel, purchase
            $table->string('type', 30);
            $table->decimal('quantity', 15, 3);        // signé : + entrée, − sortie
            $table->decimal('stock_before', 15, 3);
            $table->decimal('stock_after', 15, 3);
            $table->decimal('unit_cost', 15, 2)->nullable();

            $table->string('reference')->nullable();  // ex: PROD-20261009001, ORD-…
            $table->nullableMorphs('source');
            $table->string('note')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'product_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
