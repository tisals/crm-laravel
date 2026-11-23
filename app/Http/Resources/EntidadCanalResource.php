<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `complementar-entidad` — a contact channel of an entity.
 *
 * Shape: `{id, entidad_id, tipo, valor, etiqueta, es_principal, fuente,
 * estado}`.
 */
class EntidadCanalResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'entidad_id' => $this->entidad_id,
            'tipo' => $this->tipo,
            'valor' => $this->valor,
            'etiqueta' => $this->etiqueta,
            'es_principal' => (bool) $this->es_principal,
            'fuente' => $this->fuente,
            'estado' => $this->estado,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
