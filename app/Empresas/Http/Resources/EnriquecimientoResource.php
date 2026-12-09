<?php

namespace App\Empresas\Http\Resources;

use App\Empresas\Domain\Entities\EmpresaEnriquecida;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * PR5 of `complementar-entidad` — the enrichment payload as served by the
 * enrichment endpoints.
 *
 * Shape: `{nit, razon_social, numero_empleados, ciiu_codigo,
 * ciiu_codigos, ciiu_descripcion, clase_riesgo_num, clase_riesgo_desc,
 * sector_economico, fuente_origen, enriquecido_at}`.
 */
class EnriquecimientoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var EmpresaEnriquecida $enriched */
        $enriched = $this->resource;

        return [
            'nit' => $enriched->nit,
            'razon_social' => $enriched->razon_social,
            'numero_empleados' => $enriched->numero_empleados,
            'ciiu_codigo' => $enriched->ciiu_codigo,
            'ciiu_codigos' => $enriched->ciiu_codigos,
            'ciiu_descripcion' => $enriched->ciiu_descripcion,
            'clase_riesgo_num' => $enriched->clase_riesgo_num,
            'clase_riesgo_desc' => $enriched->clase_riesgo_desc,
            'sector_economico' => $enriched->sector_economico,
            'camara_comercio' => $enriched->camara_comercio,
            'matricula' => $enriched->matricula,
            'fuente_origen' => $enriched->fuente_origen,
            'enriquecido_at' => $enriched->enriquecido_at,
        ];
    }
}
