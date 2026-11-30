<?php

namespace App\Policies;

use App\Constants\PermissionConstants;
use App\Models\InventoryMovementBatch;
use App\Models\User;

/**
 * Historial de lotes de "Registro de movimientos".
 *
 * Los lotes nacen sólo desde esa página y, al crearse, ya modificaron el
 * inventario: aquí no se crean ni se editan. Borrar es lógico y queda para
 * quien puede borrar asientos de inventario (administradores).
 *
 * No extiende BasePolicy: no existen permisos InventoryMovementBatch.*; se
 * reutilizan los de la página de registro y ManagementInventory.delete, así
 * que no hay que volver a sembrar roles.
 */
class InventoryMovementBatchPolicy
{
    /** Dan acceso al registro de movimientos (RegisterInventoryMovements::canAccess) y a su historial. */
    public const ACCESS_PERMISSIONS = [
        PermissionConstants::FINISHED_PRODUCT_INVENTORY_UPDATE,
        PermissionConstants::RAW_MATERIALS_INVENTORY_UPDATE,
        PermissionConstants::FINISHED_PRODUCT_INVENTORY_CREATE,
        PermissionConstants::RAW_MATERIALS_INVENTORY_CREATE,
    ];

    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(self::ACCESS_PERMISSIONS);
    }

    public function view(User $user, InventoryMovementBatch $batch): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, InventoryMovementBatch $batch): bool
    {
        return false;
    }

    public function delete(User $user, InventoryMovementBatch $batch): bool
    {
        return $user->hasPermissionTo(PermissionConstants::MANAGEMENT_INVENTORY_DELETE);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, InventoryMovementBatch $batch): bool
    {
        return false;
    }

    public function forceDelete(User $user, InventoryMovementBatch $batch): bool
    {
        return false;
    }
}
