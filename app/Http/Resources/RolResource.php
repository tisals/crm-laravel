<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RolResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'estado' => $this->estado,
            // The role that manages an APP (the psychologist leader of the
            // BRP assistance): its scope is the whole client list of that
            // app, NOT the entities someone assigned to it. The form of
            // the user says so instead of promising the wrong thing.
            'alcance_app' => config('alcance.app_por_rol.'.$this->nombre),
            'created_by' => $this->created_by,
            'updated_by' => $this->updated_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
