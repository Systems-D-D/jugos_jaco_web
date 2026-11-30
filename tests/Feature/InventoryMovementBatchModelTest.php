<?php

use App\Enums\TypeInventoryManagementEnum;
use App\Models\Branch;
use App\Models\FinishedProductInventory;
use App\Models\InventoryMovementBatch;
use App\Models\InventoryMovementBatchDetail;
use App\Models\Product;
use App\Models\RawMaterialsInventory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function imbModelBatch(array $overrides = []): InventoryMovementBatch
{
    return InventoryMovementBatch::create(array_merge([
        'inventory_type' => InventoryMovementBatch::INVENTORY_FINISHED,
        'branch_id' => Branch::factory()->create()->id,
        'type' => TypeInventoryManagementEnum::ENTRADA->value,
        'description' => 'Producción',
        'user_id' => User::factory()->create()->id,
    ], $overrides));
}

function imbModelFinishedDetail(InventoryMovementBatch $batch): InventoryMovementBatchDetail
{
    $product = Product::factory()->create(['name' => 'Jugo de Naranja 500ml']);
    $inventory = FinishedProductInventory::create([
        'product_id' => $product->id, 'branch_id' => $batch->branch_id, 'stock' => 40, 'min_stock' => 5,
    ]);

    return $batch->details()->create([
        'inventoryable_type' => $inventory->getMorphClass(),
        'inventoryable_id' => $inventory->id,
        'stock' => 40,
        'quantity' => 10,
    ]);
}

// ✅ Happy path — relations
it('stores a batch with its details pointing to finished product inventories', function () {
    $batch = imbModelBatch();
    imbModelFinishedDetail($batch);

    $detail = $batch->details()->first();

    expect($batch->branch->id)->toBe($batch->branch_id)
        ->and($batch->user)->not->toBeNull()
        ->and($detail->inventoryable)->toBeInstanceOf(FinishedProductInventory::class)
        ->and($detail->batch->is($batch))->toBeTrue();
});

// ✅ Happy path — what the history shows for a finished product entrada
it('describes a finished product entrada with its labels and resulting stock', function () {
    $batch = imbModelBatch();
    $detail = imbModelFinishedDetail($batch);

    expect($detail->itemName())->toBe('Jugo de Naranja 500ml')
        ->and($detail->resultingStock())->toBe(50.0)
        ->and($batch->typeLabel())->toBe('Entrada')
        ->and($batch->inventoryTypeLabel())->toBe('Producto terminado');
});

// ⚠️ Edge case — raw materials and stock-reducing types
it('names raw material details and subtracts for salida', function () {
    $batch = imbModelBatch([
        'inventory_type' => InventoryMovementBatch::INVENTORY_RAW,
        'type' => TypeInventoryManagementEnum::SALIDA->value,
    ]);
    $raw = RawMaterialsInventory::create([
        'name' => 'Azúcar', 'unit_type' => 'kg', 'stock' => 20, 'min_stock' => 1, 'branch_id' => $batch->branch_id,
    ]);

    $detail = $batch->details()->create([
        'inventoryable_type' => $raw->getMorphClass(),
        'inventoryable_id' => $raw->id,
        'stock' => 20,
        'quantity' => 5,
    ]);

    expect($detail->itemName())->toBe('Azúcar')
        ->and($detail->resultingStock())->toBe(15.0)
        ->and($batch->inventoryTypeLabel())->toBe('Materia prima');
});

// ⚠️ Edge case — the inventory row no longer exists
it('shows a placeholder name when the inventory record is gone', function () {
    $detail = imbModelBatch()->details()->create([
        'inventoryable_type' => (new FinishedProductInventory)->getMorphClass(),
        'inventoryable_id' => 999999,
        'stock' => 1,
        'quantity' => 1,
    ]);

    expect($detail->itemName())->toBe('Producto no disponible');
});

// ❌ Soft delete keeps the row and its details
it('soft deletes a batch without removing its details', function () {
    $batch = imbModelBatch();
    $batch->details()->create([
        'inventoryable_type' => (new FinishedProductInventory)->getMorphClass(),
        'inventoryable_id' => 1, 'stock' => 1, 'quantity' => 1,
    ]);

    $batch->delete();

    expect(InventoryMovementBatch::count())->toBe(0)
        ->and(InventoryMovementBatch::withTrashed()->find($batch->id)->trashed())->toBeTrue()
        ->and(InventoryMovementBatchDetail::count())->toBe(1);
});
