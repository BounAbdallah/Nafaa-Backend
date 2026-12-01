<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Inventaires physiques : on compte le stock réel, on compare au stock
     * enregistré, puis la validation ajuste le stock (mouvement « inventory »).
     */
    public function up(): void
    {
        Schema::create('inventories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->onDelete('cascade');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference');
            $table->string('status', 20)->default('draft'); // draft, validated, cancelled
            $table->string('scope', 20)->default('all');    // all, category
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->text('note')->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'reference']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('inventory_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_id')->constrained()->onDelete('cascade');
            $table->foreignId('product_id')->constrained('products')->onDelete('cascade');
            $table->decimal('expected_quantity', 15, 3);           // stock enregistré au lancement
            $table->decimal('counted_quantity', 15, 3)->nullable(); // null = pas encore compté
            $table->decimal('stock_at_validation', 15, 3)->nullable();
            $table->decimal('adjustment', 15, 3)->nullable();      // appliqué à la validation
            $table->decimal('unit_cost', 15, 2)->default(0);
            $table->string('note')->nullable();
            $table->timestamps();

            $table->unique(['inventory_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_items');
        Schema::dropIfExists('inventories');
    }
};
