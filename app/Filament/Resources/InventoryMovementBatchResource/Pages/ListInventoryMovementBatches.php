<?php

namespace App\Filament\Resources\InventoryMovementBatchResource\Pages;

use App\Filament\Resources\InventoryMovementBatchResource;
use Filament\Resources\Pages\ListRecords;

/** Sin acciones de cabecera: los lotes se crean desde "Registro de movimientos". */
class ListInventoryMovementBatches extends ListRecords
{
    protected static string $resource = InventoryMovementBatchResource::class;
}
