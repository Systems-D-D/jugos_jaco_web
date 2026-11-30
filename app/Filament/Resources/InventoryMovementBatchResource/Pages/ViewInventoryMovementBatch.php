<?php

namespace App\Filament\Resources\InventoryMovementBatchResource\Pages;

use App\Filament\Resources\InventoryMovementBatchResource;
use App\Models\FinishedProductInventory;
use App\Models\InventoryMovementBatch;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class ViewInventoryMovementBatch extends ViewRecord
{
    protected static string $resource = InventoryMovementBatchResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()
                ->modalDescription('El lote dejará de verse en el historial. El inventario y sus movimientos no cambian.'),
        ];
    }

    protected function resolveRecord(int|string $key): Model
    {
        /** @var InventoryMovementBatch $batch */
        $batch = parent::resolveRecord($key);

        // Producto de cada línea en una sola pasada (y el nombre del producto
        // terminado), en lugar de una consulta por línea.
        $batch->load(['details.inventoryable' => function (MorphTo $morphTo) {
            $morphTo->morphWith([FinishedProductInventory::class => ['product']]);
        }]);

        // resultingStock() necesita el tipo del lote: se reutiliza el ya cargado.
        $batch->details->each->setRelation('batch', $batch);

        return $batch;
    }
}
