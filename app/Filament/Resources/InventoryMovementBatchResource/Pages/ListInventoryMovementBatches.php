<?php

namespace App\Filament\Resources\InventoryMovementBatchResource\Pages;

use App\Filament\Pages\RegisterInventoryMovements;
use App\Filament\Resources\InventoryMovementBatchResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

/**
 * Entrada al registro por lotes: los lotes no se crean aquí, sino en
 * RegisterInventoryMovements (que ya no aparece en el menú).
 */
class ListInventoryMovementBatches extends ListRecords
{
    protected static string $resource = InventoryMovementBatchResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('register')
                ->label('Registrar movimientos')
                ->icon('heroicon-o-plus')
                ->url(RegisterInventoryMovements::getUrl())
                ->visible(fn () => RegisterInventoryMovements::canAccess()),
        ];
    }
}
