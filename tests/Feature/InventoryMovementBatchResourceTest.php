<?php

use App\Enums\TypeInventoryManagementEnum;
use App\Enums\UserRole;
use App\Filament\Resources\InventoryMovementBatchResource;
use App\Filament\Resources\InventoryMovementBatchResource\Pages\ListInventoryMovementBatches;
use App\Filament\Resources\InventoryMovementBatchResource\Pages\ViewInventoryMovementBatch;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\FinishedProductInventory;
use App\Models\InventoryMovementBatch;
use App\Models\ManagementInventory;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Filament\Tables\Actions\DeleteAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function imbResUser(string $role): User
{
    $user = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
    $user->assignRole($role);

    return $user;
}

/** Lote de una salida de 50 sobre 248 de "Jugo de Naranja 500ml", con su asiento enlazado. */
function imbResBatch(): InventoryMovementBatch
{
    $branch = Branch::factory()->create(['name' => 'Sucursal Centro']);
    $product = Product::factory()->create(['name' => 'Jugo de Naranja 500ml']);
    $inventory = FinishedProductInventory::create([
        'product_id' => $product->id, 'branch_id' => $branch->id, 'stock' => 198, 'min_stock' => 5,
    ]);
    $batch = InventoryMovementBatch::create([
        'inventory_type' => InventoryMovementBatch::INVENTORY_FINISHED,
        'branch_id' => $branch->id,
        'type' => TypeInventoryManagementEnum::SALIDA->value,
        'description' => 'Traslado a sucursal norte',
        'user_id' => User::factory()->create(['name' => 'Cajera Ana'])->id,
    ]);
    $batch->details()->create([
        'inventoryable_type' => $inventory->getMorphClass(),
        'inventoryable_id' => $inventory->id,
        'stock' => 248,
        'quantity' => 50,
    ]);
    $inventory->movements()->create([
        'description' => 'Traslado a sucursal norte', 'quantity' => 50,
        'type' => TypeInventoryManagementEnum::SALIDA->value,
        'reference_id' => $batch->id, 'reference_type' => InventoryMovementBatch::class,
        'created_by' => 'Cajera Ana',
    ]);

    return $batch;
}

beforeEach(function () {
    // Ver RemainingProductsCountPageTest: se simula local para que el acceso
    // dependa sólo de las políticas, sembradas como en producción.
    config(['app.env' => 'local']);
    $this->seed(RoleSeeder::class);
});

// ✅ DoD-6 — the real cashier role sees the history and the batch lines
it('lets the cashier list and view batches', function () {
    $batch = imbResBatch();
    $this->actingAs(imbResUser(UserRole::CASHEER->value));

    $this->get(InventoryMovementBatchResource::getUrl('index'))
        ->assertOk()
        ->assertSee('Traslado a sucursal norte')
        ->assertSee('Sucursal Centro');

    $this->get(InventoryMovementBatchResource::getUrl('view', ['record' => $batch]))
        ->assertOk()
        ->assertSee('Jugo de Naranja 500ml')
        ->assertSee('248.00')   // existencia antes
        ->assertSee('198.00')   // existencia resultante
        ->assertSee('Cajera Ana');
});

// ❌ DoD-5 — cashier cannot delete
it('hides delete from the cashier and the policy denies it', function () {
    $batch = imbResBatch();
    $cashier = imbResUser(UserRole::CASHEER->value);
    $this->actingAs($cashier);

    Livewire::test(ListInventoryMovementBatches::class)
        ->assertCanSeeTableRecords([$batch])
        ->assertTableActionHidden(DeleteAction::class, $batch);

    Livewire::test(ViewInventoryMovementBatch::class, ['record' => $batch->getRouteKey()])
        ->assertActionHidden('delete');

    expect($cashier->can('delete', $batch))->toBeFalse();
});

// 🔁 S3 / DoD-5 — admin soft-deletes; inventory and ledger untouched
it('lets the admin soft delete a batch without touching stock or movements', function () {
    $batch = imbResBatch();
    $this->actingAs(imbResUser(UserRole::ADMIN->value));

    Livewire::test(ListInventoryMovementBatches::class)
        ->callTableAction(DeleteAction::class, $batch)
        ->assertCanNotSeeTableRecords([$batch]);

    expect(InventoryMovementBatch::withTrashed()->find($batch->id)->trashed())->toBeTrue()
        ->and($batch->details()->count())->toBe(1)
        ->and(ManagementInventory::where('reference_id', $batch->id)->count())->toBe(1)
        ->and((float) FinishedProductInventory::sole()->stock)->toBe(198.0);
});

// ❌ DoD-4 — no create, no edit
it('offers no create or edit for batches', function () {
    $batch = imbResBatch();
    $admin = imbResUser(UserRole::ADMIN->value);

    expect(array_keys(InventoryMovementBatchResource::getPages()))->toBe(['index', 'view'])
        ->and($admin->can('create', InventoryMovementBatch::class))->toBeFalse()
        ->and($admin->can('update', $batch))->toBeFalse();
});

// ❌ users without inventory permissions cannot open the history
it('forbids the history to a user without inventory permissions', function () {
    $this->actingAs(User::factory()->create(['employee_id' => Employee::factory()->create()->id]));

    $this->get(InventoryMovementBatchResource::getUrl('index'))->assertForbidden();
});

// ⚠️ Review W2 — later Livewire requests on the view page do not query per line
it('does not query per line on later requests of the view page', function () {
    $batch = imbResBatch();
    foreach (['Jugo de Mango 1L', 'Jugo de Piña 500ml'] as $name) {
        $inventory = FinishedProductInventory::create([
            'product_id' => Product::factory()->create(['name' => $name])->id,
            'branch_id' => $batch->branch_id, 'stock' => 10, 'min_stock' => 1,
        ]);
        $batch->details()->create([
            'inventoryable_type' => $inventory->getMorphClass(),
            'inventoryable_id' => $inventory->id, 'stock' => 10, 'quantity' => 1,
        ]);
    }
    $this->actingAs(imbResUser(UserRole::ADMIN->value));

    $component = Livewire::test(ViewInventoryMovementBatch::class, ['record' => $batch->getRouteKey()]);

    DB::enableQueryLog();
    $component->mountAction('delete')->assertSee('Jugo de Piña 500ml');
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    $countFrom = fn (string $table) => $queries->filter(fn ($q) => str_contains($q, "from \"{$table}\""))->count();

    expect($countFrom('finished_product_inventories'))->toBeLessThanOrEqual(1)
        ->and($countFrom('products'))->toBeLessThanOrEqual(1)
        ->and($countFrom('inventory_movement_batches'))->toBeLessThanOrEqual(1);
});
