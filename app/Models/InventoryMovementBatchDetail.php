<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Un producto dentro de un lote: qué inventario se movió, cuánto había antes
 * (stock) y cuánto se movió (quantity).
 */
class InventoryMovementBatchDetail extends Model
{
    protected $fillable = [
        'inventory_movement_batch_id',
        'inventoryable_type',
        'inventoryable_id',
        'stock',
        'quantity',
    ];

    protected $casts = [
        'stock' => 'decimal:2',
        'quantity' => 'decimal:2',
    ];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(InventoryMovementBatch::class, 'inventory_movement_batch_id');
    }

    /** FinishedProductInventory o RawMaterialsInventory. */
    public function inventoryable(): MorphTo
    {
        return $this->morphTo();
    }

    public function itemName(): string
    {
        $item = $this->inventoryable;

        return match (true) {
            $item instanceof RawMaterialsInventory => $item->name,
            $item instanceof FinishedProductInventory => $item->product?->name ?? "Producto #{$item->product_id}",
            default => 'Producto no disponible',
        };
    }

    /** Existencia que quedó después de aplicar el movimiento. */
    public function resultingStock(): float
    {
        return $this->batch->reducesStock()
            ? (float) $this->stock - (float) $this->quantity
            : (float) $this->stock + (float) $this->quantity;
    }
}
