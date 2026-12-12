<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cabecera de cada lote enviado desde "Registro de movimientos": deja el
     * rastro de qué registró el usuario en esa operación. Los asientos por
     * producto siguen en management_inventory, enlazados con
     * reference_type = InventoryMovementBatch.
     */
    public function up(): void
    {
        Schema::create('inventory_movement_batches', function (Blueprint $table) {
            $table->id();
            $table->string('inventory_type', 20); // finished | raw
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('type', 20); // TypeInventoryManagementEnum
            $table->string('description');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['branch_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_movement_batches');
    }
};
