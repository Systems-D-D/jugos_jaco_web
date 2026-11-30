<?php

namespace App\Models;

use App\Enums\TypeInventoryManagementEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Lote de movimientos registrado desde "Registro de movimientos".
 *
 * Es inmutable: cuando se crea, el inventario ya fue modificado. Borrarlo
 * (lógicamente) sólo lo oculta del historial; no revierte existencias ni
 * toca los asientos de management_inventory que lo referencian.
 */
class InventoryMovementBatch extends Model
{
    use SoftDeletes;

    public const INVENTORY_FINISHED = 'finished';

    public const INVENTORY_RAW = 'raw';

    protected $fillable = [
        'inventory_type',
        'branch_id',
        'type',
        'description',
        'user_id',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function details(): HasMany
    {
        // chaperone: cada línea recibe este lote como `batch` sin otra consulta
        // (resultingStock() lo necesita).
        return $this->hasMany(InventoryMovementBatchDetail::class)->chaperone('batch');
    }

    /** @return array<string, string> */
    public static function inventoryTypeOptions(): array
    {
        return [
            self::INVENTORY_FINISHED => 'Producto terminado',
            self::INVENTORY_RAW => 'Materia prima',
        ];
    }

    public function inventoryTypeLabel(): string
    {
        return self::inventoryTypeOptions()[$this->inventory_type] ?? (string) $this->inventory_type;
    }

    public function typeLabel(): string
    {
        return TypeInventoryManagementEnum::tryFrom((string) $this->type)?->getLabel() ?? (string) $this->type;
    }

    public function reducesStock(): bool
    {
        return in_array($this->type, [
            TypeInventoryManagementEnum::SALIDA->value,
            TypeInventoryManagementEnum::DANADO->value,
        ], true);
    }
}
