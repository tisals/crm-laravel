<?php

namespace App\Empresas\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * PR5 of `complementar-entidad` — the homonymia candidates awaiting a pick.
 *
 * Shape: `{razon_social, nit, camara_comercio, ciudad, fuente_origen}`.
 */
class CandidatosResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // The candidates travel as plain arrays (they are persisted in a
        // JSON column), and a JsonResource reads its fields with the
        // property syntax — which does not work on an array.
        $candidato = (array) $this->resource;

        return [
            'razon_social' => (string) ($candidato['razon_social'] ?? ''),
            'nit' => (string) ($candidato['nit'] ?? ''),
            'camara_comercio' => (string) ($candidato['camara_comercio'] ?? ''),
            'ciudad' => (string) ($candidato['ciudad'] ?? ''),
            'fuente_origen' => (string) ($candidato['fuente_origen'] ?? ''),
        ];
    }
}
