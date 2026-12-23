<?php

namespace App\Http\Resources;

use App\Application\Services\AlcanceRolService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UsuarioResource extends JsonResource
{
    public function __construct(
        $resource,
        private readonly AlcanceRolService $alcance,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $rolNombre = $this->rol?->nombre;

        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'email' => $this->email,
            // El telefono con el que la persona puede entrar.
            'telefono' => $this->telefono,
            'rol_id' => $this->rol_id,
            'rol_nombre' => $rolNombre,
            // 'staff' (the access comes from the user) or 'cliente' (it
            // comes from its tenant). The screen groups the people by it.
            'categoria' => $this->alcance->categoriaDeRol($rolNombre),
            'estado' => $this->estado,
            'created_by' => $this->created_by,
            'updated_by' => $this->updated_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
