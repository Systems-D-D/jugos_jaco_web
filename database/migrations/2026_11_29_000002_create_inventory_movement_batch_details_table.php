<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_movement_batch_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_movement_batch_id');
            // Nombres explícitos: los que genera Laravel superan los 64
            // caracteres que admite MySQL para identificadores.
            $table->foreign('inventory_movement_batch_id', 'imb_details_batch_id_foreign')
                ->references('id')
                ->on('inventory_movement_batches')
                ->cascadeOnDelete();
            // FinishedProductInventory o RawMaterialsInventory, según el lote.
            $table->morphs('inventoryable', 'imb_details_inventoryable_index');
            $table->decimal('stock', 10, 2); // existencia ANTES del movimiento
            $table->decimal('quantity', 10, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_movement_batch_details');
    }
};
