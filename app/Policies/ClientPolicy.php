<?php

namespace App\Policies;

class ClientPolicy extends BasePolicy
{
    /**
     * Nombre del modelo para generar los permisos
     */
    protected string $modelName = 'Client';
}
