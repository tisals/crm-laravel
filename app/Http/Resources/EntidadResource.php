<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EntidadResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tipo_persona' => $this->tipo_persona,
            'tipo_id' => $this->tipo_id,
            'identificacion' => $this->identificacion,
            'nombre' => $this->nombre,
            'nombre_comercial' => $this->nombre_comercial,
            // The company this brand belongs to (a brand has no tax id of
            // its own: the NIT is the company's).
            'empresa_id' => $this->empresa_id,
            'direccion' => $this->direccion,
            'ciudad_cod' => $this->ciudad_cod,
            'dominio' => $this->dominio,
            'email' => $this->email,
            'telefono' => $this->telefono,
            'cantidad_empleados' => $this->cantidad_empleados,
            'rut' => $this->rut,
            'logo' => $this->logo,
            'estado' => $this->estado,
            // PR1 of `complementar-entidad`: the company's public data,
            // resolved from the national registry (Confecamaras) and the
            // Decreto 768/2022 table.
            'nit' => $this->nit,
            'ciiu_codigo' => $this->ciiu_codigo,
            'ciiu_codigos' => $this->ciiu_codigos ?? [],
            'clase_riesgo_ul_num' => $this->clase_riesgo_ul_num,
            'clase_riesgo_ul_desc' => $this->clase_riesgo_ul_desc,
            'sector_economico' => $this->sector_economico,
            'camara_comercio' => $this->camara_comercio,
            'matricula' => $this->matricula,
            'fuente_enriquecimiento' => $this->fuente_enriquecimiento,
            // The registry's own state: ACTIVA, CANCELADA, "MATRICULA NUEVA,
            // CONSTITUCION POR TRASLADO"... A company that is not active is
            // still enriched — the CRM needs to know it is gone.
            'estado_registro' => $this->estado_registro,
            'enriquecido_at' => $this->enriquecido_at?->toIso8601String(),
            // PR5 of `complementar-entidad`: 'pending' | 'enriched' |
            // 'needs_selection' | 'failed' | 'skipped'.
            'enrichment_status' => $this->enrichment_status,
            'created_by' => $this->created_by,
            'updated_by' => $this->updated_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
