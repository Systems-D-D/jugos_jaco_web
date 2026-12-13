<?php

namespace App\Policies;

use App\Constants\PermissionConstants;
use App\Models\User;

class ClientPolicy extends BasePolicy
{
    /**
     * Nombre del modelo para generar los permisos
     */
    protected string $modelName = 'Client';

    /** Restaurar un cliente eliminado: quien puede eliminarlo (administradores). */
    public function restore(User $user, $model): bool
    {
        return $user->hasPermissionTo(PermissionConstants::CLIENT_DELETE);
    }

    /** El borrado es sólo lógico: nadie elimina un cliente de forma definitiva. */
    public function forceDelete(User $user, $model): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }
}
