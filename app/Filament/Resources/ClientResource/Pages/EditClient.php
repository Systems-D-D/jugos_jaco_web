<?php

namespace App\Filament\Resources\ClientResource\Pages;

use App\Filament\Resources\ClientResource;
use App\Models\Client;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditClient extends EditRecord
{
    protected static string $resource = ClientResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),
            // Borrado lógico: se conservan fotos, días de visita, visitas y
            // equipos para poder restaurar al cliente tal como estaba.
            Actions\DeleteAction::make()
                ->modalDescription('El cliente dejará de aparecer en la app y en la web. Un administrador puede restaurarlo.')
                ->successNotificationTitle('Cliente eliminado')
                ->before(function (Client $record, Actions\DeleteAction $action) {
                    if ($record->hasPendingAccountsReceivable()) {
                        Notification::make()
                            ->title('No se puede eliminar el cliente')
                            ->body('Tiene cuentas por cobrar pendientes. Liquídelas o anúlelas antes de eliminarlo.')
                            ->danger()
                            ->send();

                        $action->cancel();
                    }
                }),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->record]);
    }
}
