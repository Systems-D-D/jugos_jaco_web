<?php

use App\Constants\PermissionConstants;
use App\Enums\TypeInventoryManagementEnum;
use App\Filament\Pages\RegisterInventoryMovements;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\FinishedProductInventory;
use App\Models\InventoryMovementBatch;
use App\Models\InventoryMovementBatchDetail;
use App\Models\ManagementInventory;
use App\Models\Product;
use App\Models\RawMaterialsInventory;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function imbRegUser(): User
{
    $user = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
    Permission::findOrCreate(PermissionConstants::FINISHED_PRODUCT_INVENTORY_CREATE, 'web');
    Permission::findOrCreate(PermissionConstants::RAW_MATERIALS_INVENTORY_CREATE, 'web');
    $user->givePermissionTo([
        PermissionConstants::FINISHED_PRODUCT_INVENTORY_CREATE,
        PermissionConstants::RAW_MATERIALS_INVENTORY_CREATE,
    ]);

    return $user;
}

function imbRegInventory(Branch $branch, string $name, float $stock): FinishedProductInventory
{
    $product = Product::factory()->create(['name' => $name, 'is_active' => true]);

    return FinishedProductInventory::create([
        'product_id' => $product->id, 'branch_id' => $branch->id, 'stock' => $stock, 'min_stock' => 5,
    ]);
}

function imbRegSubmit(Branch $branch, string $type, string $description, array $lines, string $inventory = RegisterInventoryMovements::TYPE_FINISHED)
{
    return Livewire::test(RegisterInventoryMovements::class)
        ->fillForm([
            'inventory_type' => $inventory,
            'branch_id' => $branch->id,
            'type' => $type,
            'description' => $description,
        ])
        ->set('lines', $lines)
        ->call('register');
}

beforeEach(function () {
    $this->user = imbRegUser();
    $this->actingAs($this->user);
    $this->branch = Branch::factory()->create();
});

// ✅ DoD-1 / DoD-2
it('records the batch header, a detail per product with the stock before, and links every movement', function () {
    $naranja = imbRegInventory($this->branch, 'Jugo de Naranja 500ml', 248);
    $mango = imbRegInventory($this->branch, 'Jugo de Mango 1L', 112);

    imbRegSubmit($this->branch, TypeInventoryManagementEnum::SALIDA->value, 'Traslado a sucursal norte', [
        ['inventory_id' => $naranja->id, 'quantity' => 50],
        ['inventory_id' => $mango->id, 'quantity' => 20],
    ])->assertHasNoFormErrors();

    $batch = InventoryMovementBatch::sole();

    expect($batch->inventory_type)->toBe(InventoryMovementBatch::INVENTORY_FINISHED)
        ->and($batch->branch_id)->toBe($this->branch->id)
        ->and($batch->type)->toBe(TypeInventoryManagementEnum::SALIDA->value)
        ->and($batch->description)->toBe('Traslado a sucursal norte')
        ->and($batch->user_id)->toBe($this->user->id);

    $details = $batch->details()->orderBy('id')->get();
    expect($details)->toHaveCount(2)
        ->and($details[0]->inventoryable->is($naranja))->toBeTrue()
        ->and((float) $details[0]->stock)->toBe(248.0)
        ->and((float) $details[0]->quantity)->toBe(50.0)
        ->and((float) $details[1]->stock)->toBe(112.0)
        ->and((float) $details[1]->quantity)->toBe(20.0);

    $movements = ManagementInventory::all();
    expect($movements)->toHaveCount(2)
        ->and($movements->pluck('reference_type')->unique()->values()->all())->toBe([InventoryMovementBatch::class])
        ->and($movements->pluck('reference_id')->unique()->values()->all())->toBe([$batch->id]);

    expect((float) $naranja->fresh()->stock)->toBe(198.0);
});

// ⚠️ Raw materials use the polymorphic reference
it('records raw material batches against RawMaterialsInventory', function () {
    $azucar = RawMaterialsInventory::create([
        'name' => 'Azúcar', 'unit_type' => 'kg', 'stock' => 30, 'min_stock' => 1, 'branch_id' => $this->branch->id,
    ]);

    imbRegSubmit($this->branch, TypeInventoryManagementEnum::ENTRADA->value, 'Compra', [
        ['inventory_id' => $azucar->id, 'quantity' => 10],
    ], RegisterInventoryMovements::TYPE_RAW)->assertHasNoFormErrors();

    $detail = InventoryMovementBatchDetail::sole();

    expect(InventoryMovementBatch::sole()->inventory_type)->toBe(InventoryMovementBatch::INVENTORY_RAW)
        ->and($detail->inventoryable->is($azucar))->toBeTrue()
        ->and((float) $detail->stock)->toBe(30.0);
});

// ❌ S1 / DoD-3
it('leaves no batch when one line fails', function () {
    $naranja = imbRegInventory($this->branch, 'Jugo de Naranja 500ml', 248);
    $pina = imbRegInventory($this->branch, 'Jugo de Piña 500ml', 10);

    imbRegSubmit($this->branch, TypeInventoryManagementEnum::SALIDA->value, 'Traslado', [
        ['inventory_id' => $naranja->id, 'quantity' => 50],
        ['inventory_id' => $pina->id, 'quantity' => 999],
    ])->assertNotified('No se registró ningún movimiento');

    expect(InventoryMovementBatch::withTrashed()->count())->toBe(0)
        ->and(InventoryMovementBatchDetail::count())->toBe(0)
        ->and(ManagementInventory::count())->toBe(0)
        ->and((float) $naranja->fresh()->stock)->toBe(248.0);
});

// 🔁 S2 — two consecutive batches stay separate
it('keeps two consecutive batches separate', function () {
    $naranja = imbRegInventory($this->branch, 'Jugo de Naranja 500ml', 100);
    $mango = imbRegInventory($this->branch, 'Jugo de Mango 1L', 100);

    imbRegSubmit($this->branch, TypeInventoryManagementEnum::ENTRADA->value, 'Producción mañana', [
        ['inventory_id' => $naranja->id, 'quantity' => 10],
    ])
        ->fillForm(['description' => 'Producción tarde'])
        ->set('lines', [['inventory_id' => $mango->id, 'quantity' => 5]])
        ->call('register')
        ->assertHasNoFormErrors();

    $batches = InventoryMovementBatch::with('details')->orderBy('id')->get();

    expect($batches)->toHaveCount(2)
        ->and($batches[0]->description)->toBe('Producción mañana')
        ->and($batches[1]->description)->toBe('Producción tarde')
        ->and($batches[0]->details->pluck('inventoryable_id')->all())->toBe([$naranja->id])
        ->and($batches[1]->details->pluck('inventoryable_id')->all())->toBe([$mango->id])
        ->and((float) $batches[1]->details[0]->stock)->toBe(100.0);
});

// ❌ S4 — a line from another branch is rejected
it('rejects a line whose inventory belongs to another branch', function () {
    $otherBranch = Branch::factory()->create();
    $foreign = imbRegInventory($otherBranch, 'Jugo de Naranja 500ml', 50);

    imbRegSubmit($this->branch, TypeInventoryManagementEnum::ENTRADA->value, 'Producción', [
        ['inventory_id' => $foreign->id, 'quantity' => 10],
    ])->assertNotified('No se registró ningún movimiento');

    expect(InventoryMovementBatch::withTrashed()->count())->toBe(0)
        ->and(ManagementInventory::count())->toBe(0)
        ->and((float) $foreign->fresh()->stock)->toBe(50.0);
});

// ❌ Permission re-checked on write (KB M0003)
it('re-checks the permission before registering', function () {
    $naranja = imbRegInventory($this->branch, 'Jugo de Naranja 500ml', 100);

    $component = Livewire::test(RegisterInventoryMovements::class)
        ->fillForm([
            'inventory_type' => RegisterInventoryMovements::TYPE_FINISHED,
            'branch_id' => $this->branch->id,
            'type' => TypeInventoryManagementEnum::ENTRADA->value,
            'description' => 'Producción',
        ])
        ->set('lines', [['inventory_id' => $naranja->id, 'quantity' => 10]]);

    $this->user->revokePermissionTo([
        PermissionConstants::FINISHED_PRODUCT_INVENTORY_CREATE,
        PermissionConstants::RAW_MATERIALS_INVENTORY_CREATE,
    ]);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $component->call('register')->assertForbidden();

    expect(InventoryMovementBatch::withTrashed()->count())->toBe(0)
        ->and((float) $naranja->fresh()->stock)->toBe(100.0);
});

// ❌ Review B3 — finished stock is an integer column: no fractional quantities
it('rejects a fractional quantity for finished products', function () {
    $naranja = imbRegInventory($this->branch, 'Jugo de Naranja 500ml', 10);

    imbRegSubmit($this->branch, TypeInventoryManagementEnum::SALIDA->value, 'Traslado', [
        ['inventory_id' => $naranja->id, 'quantity' => '2.5'],
    ])->assertHasErrors(['lines.0.quantity']);

    expect(InventoryMovementBatch::withTrashed()->count())->toBe(0)
        ->and((float) $naranja->fresh()->stock)->toBe(10.0);
});

// ✅ Review B3 — raw materials keep accepting decimals
it('accepts a fractional quantity for raw materials', function () {
    $azucar = RawMaterialsInventory::create([
        'name' => 'Azúcar', 'unit_type' => 'kg', 'stock' => 30, 'min_stock' => 1, 'branch_id' => $this->branch->id,
    ]);

    imbRegSubmit($this->branch, TypeInventoryManagementEnum::SALIDA->value, 'Producción', [
        ['inventory_id' => $azucar->id, 'quantity' => '2.5'],
    ], RegisterInventoryMovements::TYPE_RAW)->assertHasNoErrors();

    expect((float) InventoryMovementBatchDetail::sole()->quantity)->toBe(2.5);
});

// ❌ Review W7 / B2 — quantities that the decimal(10,2) columns cannot store
it('rejects quantities below 0.01 or beyond the column range', function (string $quantity) {
    $azucar = RawMaterialsInventory::create([
        'name' => 'Azúcar', 'unit_type' => 'kg', 'stock' => 30, 'min_stock' => 1, 'branch_id' => $this->branch->id,
    ]);

    imbRegSubmit($this->branch, TypeInventoryManagementEnum::ENTRADA->value, 'Compra', [
        ['inventory_id' => $azucar->id, 'quantity' => $quantity],
    ], RegisterInventoryMovements::TYPE_RAW)->assertHasErrors(['lines.0.quantity']);

    expect(InventoryMovementBatch::withTrashed()->count())->toBe(0);
})->with(['0.001', '100000000']);

// ❌ Review W1 — header values must be among the offered options
it('rejects header values outside the offered options', function (array $override) {
    $naranja = imbRegInventory($this->branch, 'Jugo de Naranja 500ml', 10);

    Livewire::test(RegisterInventoryMovements::class)
        ->fillForm(array_merge([
            'inventory_type' => RegisterInventoryMovements::TYPE_FINISHED,
            'branch_id' => $this->branch->id,
            'type' => TypeInventoryManagementEnum::ENTRADA->value,
            'description' => 'Producción',
        ], $override))
        ->set('lines', [['inventory_id' => $naranja->id, 'quantity' => 1]])
        ->call('register')
        ->assertHasFormErrors([array_key_first($override)]);

    expect(InventoryMovementBatch::withTrashed()->count())->toBe(0);
})->with([
    'inventory type' => [['inventory_type' => 'xx']],
    'movement type' => [['type' => 'robo']],
    'branch' => [['branch_id' => 999999]],
]);

// ❌ Review B2 — database errors are logged, never shown to the user
it('shows a generic message and reports the exception on a database error', function () {
    Exceptions::fake();
    $naranja = imbRegInventory($this->branch, 'Jugo de Naranja 500ml', 10);

    InventoryMovementBatchDetail::creating(function () {
        throw new QueryException('sqlite', 'insert into secret_table values (?)', [1], new Exception('boom'));
    });

    imbRegSubmit($this->branch, TypeInventoryManagementEnum::ENTRADA->value, 'Producción', [
        ['inventory_id' => $naranja->id, 'quantity' => 1],
    ])->assertNotified(
        Notification::make()
            ->title('No se registró ningún movimiento')
            ->body('Ocurrió un error al guardar el lote. Intente de nuevo; si persiste, avise al administrador.')
            ->danger()
            ->persistent()
    );

    expect(InventoryMovementBatch::withTrashed()->count())->toBe(0);

    Exceptions::assertReported(QueryException::class);
});

// 🔁 Review r2 N1 — lines are locked (and stored) in inventory id order, whatever order they were entered
it('processes the lines in inventory id order to keep a fixed lock order', function () {
    $first = imbRegInventory($this->branch, 'Jugo de Naranja 500ml', 100);
    $second = imbRegInventory($this->branch, 'Jugo de Mango 1L', 100);

    imbRegSubmit($this->branch, TypeInventoryManagementEnum::ENTRADA->value, 'Producción', [
        ['inventory_id' => $second->id, 'quantity' => 1],
        ['inventory_id' => $first->id, 'quantity' => 1],
    ])->assertHasNoErrors();

    expect(InventoryMovementBatchDetail::orderBy('id')->pluck('inventoryable_id')->all())
        ->toBe([$first->id, $second->id]);
});

// ❌ Review r2 N3 — more than 2 decimals would be rounded differently in stock and history
it('rejects raw material quantities with more than two decimals', function () {
    $azucar = RawMaterialsInventory::create([
        'name' => 'Azúcar', 'unit_type' => 'kg', 'stock' => 30, 'min_stock' => 1, 'branch_id' => $this->branch->id,
    ]);

    imbRegSubmit($this->branch, TypeInventoryManagementEnum::SALIDA->value, 'Producción', [
        ['inventory_id' => $azucar->id, 'quantity' => '2.555'],
    ], RegisterInventoryMovements::TYPE_RAW)->assertHasErrors(['lines.0.quantity']);

    expect((float) $azucar->fresh()->stock)->toBe(30.0);
});

// ❌ Review r2 N6 — a tampered inventory id is rejected, not a 500
it('rejects a line whose inventory id is not a number', function () {
    imbRegSubmit($this->branch, TypeInventoryManagementEnum::ENTRADA->value, 'Producción', [
        ['inventory_id' => [1, 2], 'quantity' => 1],
    ])->assertOk();

    expect(InventoryMovementBatch::withTrashed()->count())->toBe(0);
});
