<?php

namespace App\Empresas\Infrastructure\Persistence;

use App\Empresas\Domain\Entities\EmpresaEnriquecida;
use App\Empresas\Domain\Ports\EnriquecimientoRepository;
use App\Models\Entidad;

/**
 * PR3 of `complementar-entidad` — Eloquent implementation of the
 * `EnriquecimientoRepository` port.
 *
 * The enrichment completes the entity's OWN columns: the company's tax id,
 * its CIIU codes, its risk class and its economic sector live in `entidad`
 * next to the fields the front already reads. There is no annex table.
 *
 * The columns are assigned one by one (not with `fill()`) so the mass
 * assignment guard keeps them out of reach of a generic `PUT /entidad/{id}`.
 */
class EloquentEnriquecimientoRepository implements EnriquecimientoRepository
{
    public function upsert(int $entidadId, EmpresaEnriquecida $data): void
    {
        $entidad = Entidad::find($entidadId);

        if ($entidad === null) {
            return;
        }

        $entidad->nit = $data->nit;
        $entidad->ciiu_codigo = $data->ciiu_codigo;
        $entidad->ciiu_codigos = $data->ciiu_codigos;
        $entidad->clase_riesgo_ul_num = $data->clase_riesgo_num;
        $entidad->clase_riesgo_ul_desc = $data->clase_riesgo_desc;
        $entidad->sector_economico = $data->sector_economico;
        $entidad->camara_comercio = $data->camara_comercio;
        $entidad->matricula = $data->matricula;
        $entidad->fuente_enriquecimiento = $data->fuente_origen;
        $entidad->enriquecido_at = $data->enriquecido_at;
        $entidad->enrichment_status = 'enriched';
        // The homonimia list is resolved: it must not outlive the pick.
        $entidad->candidatos_json = null;

        // The headcount only exists for a regional source; a zero means
        // "unknown", so the value the CRM already had is kept.
        if ($data->numero_empleados > 0) {
            $entidad->cantidad_empleados = $data->numero_empleados;
        }

        $entidad->save();
    }

    public function findByEntidadId(int $entidadId): ?Entidad
    {
        /** @var Entidad|null $entidad */
        $entidad = Entidad::find($entidadId);

        return $entidad;
    }

    public function candidatos(int $entidadId): array
    {
        $entidad = $this->findByEntidadId($entidadId);

        if ($entidad === null) {
            return [];
        }

        $candidatos = $entidad->candidatos_json;

        return is_array($candidatos) ? $candidatos : [];
    }

    public function needsSelection(int $entidadId): bool
    {
        $entidad = $this->findByEntidadId($entidadId);

        return $entidad !== null && $entidad->enrichment_status === 'needs_selection';
    }

    /**
     * PR3 helper (not part of the port): persist the candidate list
     * emitted by the `EmpresaEnriquecimientoNecesitaSeleccion` event.
     */
    public function recordNeedsSelection(int $entidadId, array $candidatos): void
    {
        $entidad = $this->findByEntidadId($entidadId);

        if ($entidad === null) {
            return;
        }

        $entidad->enrichment_status = 'needs_selection';
        $entidad->candidatos_json = $candidatos;
        $entidad->save();
    }
}
