<?php

use App\Enums\TypeInventoryManagementEnum;
use App\Enums\UserRole;
use App\Filament\Pages\RegisterInventoryMovements;
use App\Filament\Resources\InventoryMovementBatchResource;
use App\Filament\Resources\InventoryMovementBatchResource\Pages\ListInventoryMovementBatches;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\FinishedProductInventory;
use App\Models\InventoryMovementBatch;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Filament\Notifications\Actions\Action as NotificationAction;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['app.env' => 'local']);
    $this->seed(RoleSeeder::class);
    $this->cashier = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
    $this->cashier->assignRole(UserRole::CASHEER->value);
    $this->actingAs($this->cashier);
});

// ✅ The batch history is the menu entry; registering is reached from it
it('names the history "Movimientos por lotes" and keeps the register page out of the menu', function () {
    expect(InventoryMovementBatchResource::getNavigationLabel())->toBe('Movimientos por lotes')
        ->and(RegisterInventoryMovements::canAccess())->toBeTrue()
        ->and(RegisterInventoryMovements::shouldRegisterNavigation())->toBeFalse();
});

// ✅ History → register
it('offers "Registrar movimientos" on the history list', function () {
    Livewire::test(ListInventoryMovementBatches::class)
        ->assertActionVisible('register')
        ->assertActionHasUrl('register', RegisterInventoryMovements::getUrl());
});

// ✅ Register → history
it('offers "Ver historial" on the register page', function () {
    Livewire::test(RegisterInventoryMovements::class)
        ->assertActionVisible('history')
        ->assertActionHasUrl('history', InventoryMovementBatchResource::getUrl('index'));
});

// ✅ The success notification links to the batch just saved
it('links the success notification to the new batch', function () {
    $branch = Branch::factory()->create();
    $inventory = FinishedProductInventory::create([
        'product_id' => Product::factory()->create(['is_active' => true])->id,
        'branch_id' => $branch->id, 'stock' => 10, 'min_stock' => 1,
    ]);

    $component = Livewire::test(RegisterInventoryMovements::class)
        ->fillForm([
            'inventory_type' => RegisterInventoryMovements::TYPE_FINISHED,
            'branch_id' => $branch->id,
            'type' => TypeInventoryManagementEnum::ENTRADA->value,
            'description' => 'Producción',
        ])
        ->set('lines', [['inventory_id' => $inventory->id, 'quantity' => 5]])
        ->call('register');

    $batch = InventoryMovementBatch::sole();

    $component->assertNotified(
        Notification::make()
            ->title('Movimiento registrado')
            ->body('Entrada · Producción')
            ->success()
            ->actions([
                NotificationAction::make('view')
                    ->label('Ver lote')
                    ->url(InventoryMovementBatchResource::getUrl('view', ['record' => $batch])),
            ])
    );
});
