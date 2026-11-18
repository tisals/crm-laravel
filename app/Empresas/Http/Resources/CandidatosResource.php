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
        return [
            'razon_social' => (string) ($this->razon_social ?? ''),
            'nit' => (string) ($this->nit ?? ''),
            'camara_comercio' => (string) ($this->camara_comercio ?? ''),
            'ciudad' => (string) ($this->ciudad ?? ''),
            'fuente_origen' => (string) ($this->fuente_origen ?? ''),
        ];
    }
}
