<?php

namespace App\Filament\Resources\InventoryMovementBatchResource\Pages;

use App\Filament\Resources\InventoryMovementBatchResource;
use App\Models\FinishedProductInventory;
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
        return $this->loadLines(parent::resolveRecord($key));
    }

    /**
     * Livewire restaura el lote sólo por su clave en cada request posterior
     * (por ejemplo, al abrir el modal de borrar), sin sus relaciones: se
     * vuelven a cargar aquí para no consultar línea por línea.
     */
    public function hydrate(): void
    {
        $this->loadLines($this->getRecord());
    }

    /** Producto de cada línea (y su nombre, en producto terminado) en una sola pasada. */
    private function loadLines(Model $batch): Model
    {
        return $batch->loadMissing(['details.inventoryable' => function (MorphTo $morphTo) {
            $morphTo->morphWith([FinishedProductInventory::class => ['product']]);
        }]);
    }
}
