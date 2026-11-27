<?php

namespace App\Frio\Services;

use App\Frio\Models\FrioCampania;
use App\Models\Entidad;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\CRM\Models\Contacto;
use Modules\CRM\Models\Oportunidad;
use Modules\CRM\Models\PipelineEtapa;

/**
 * The pipeline row of a cold contact.
 *
 * The `GC-{SS}-{YYYY}-{NNN}` code belongs to the OFFER: it is what the
 * quotation (the PDF, the email, the negotiation) shows, and it is minted
 * by `OportunidadController` when someone creates a real opportunity from
 * the front.
 *
 * A cold contact is not an offer: it has no `detalle_oportunidad`, no
 * products, no price. Minting an offer code for it would burn the offer
 * numbering (6.000 cold contacts would exhaust a year's worth of quotes in
 * one afternoon) and would make the pipeline show quotes that do not
 * exist.
 *
 * So the cold row gets its own simple code: `TIS-000123` (the campaign's
 * code + the row's id). When the contact converts and the offer is
 * created, THAT opportunity gets the GC code, through the normal flow.
 */
class CrearOportunidadFrioService
{
    /**
     * The pipeline row of a cold contact, with its simple code.
     */
    public function crear(Entidad $entidad, Contacto $contacto, FrioCampania $campania): ?Oportunidad
    {
        if ($campania->pipeline_id === null) {
            return null;
        }

        $etapa = PipelineEtapa::where('pipeline_id', $campania->pipeline_id)
            ->orderBy('orden')
            ->first();

        if ($etapa === null) {
            return null;
        }

        $oportunidad = DB::transaction(function () use ($entidad, $contacto, $campania, $etapa): Oportunidad {
            // `oportunidad.codigo` is NOT NULL and UNIQUE, and the cold code
            // needs the id of the row (the id is minted by the insert). So
            // the row goes in with a temporary placeholder and the real
            // code is stamped right after, inside the same transaction:
            // either the row has its final code or it does not exist.
            $oportunidad = Oportunidad::create([
                'entidad_id' => $entidad->id,
                'contacto_id' => $contacto->id,
                'pipeline_id' => $campania->pipeline_id,
                'pipeline_etapa_id' => $etapa->id,
                'codigo' => 'TMP-'.Str::upper(Str::random(10)),
                // `oportunidad.fecha` is NOT NULL.
                'fecha' => now()->toDateString(),
                'estado' => 'Activa',
                'fuente_canal' => 'Frio',
                'linea_negocio' => $campania->marca ?? 'Tecnoinnsoft',
                'observaciones' => 'Suscrito a la campaña de contacto frío '.$campania->codigo.'.',
            ]);

            // The code needs the id, so it is stamped right after the insert.
            $oportunidad->codigo = $this->codigo($campania, (int) $oportunidad->id);
            $oportunidad->save();

            return $oportunidad;
        });

        return $oportunidad;
    }

    /**
     * The simple code of a cold row: the campaign's code + the row's id.
     */
    public function codigo(FrioCampania $campania, int $oportunidadId): string
    {
        return Str::upper($campania->codigo).'-'.str_pad((string) $oportunidadId, 6, '0', STR_PAD_LEFT);
    }
}

