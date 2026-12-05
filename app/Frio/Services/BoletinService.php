<?php

namespace App\Frio\Services;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioGrupo;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;

/**
 * The bulletin of the brand.
 *
 * The bulletin is NOT a new thing to send: it is a CAMPAIGN of this same
 * engine (its own quota, its own unsubscribe, its own tracking), whose
 * steps are the digests, one per week. The list is the subscribers of that
 * campaign: there is no second list to keep in sync.
 *
 * Who is on it: the people who CLICKED the link of the last cold email.
 * The click is the consent, and it is recorded as one: the footer of every
 * message says "...y, si usted lo autoriza, comunicaciones sobre el
 * diagnostico digital", so nobody can be added to a list without having
 * asked for it.
 */
class BoletinService
{
    /**
     * The code of the bulletin campaign.
     */
    public const CODIGO = 'BOLETIN-TIS';

    /**
     * How many digests the campaign starts with (one per week).
     */
    public const DIGESTS = 6;

    /**
     * The bulletin campaign.
     */
    public function campania(): ?FrioCampania
    {
        return FrioCampania::where('codigo', self::CODIGO)->first();
    }

    /**
     * Adds the contact to the bulletin (the click of the last cold email).
     *
     * It is idempotent: two clicks are still one person on the list.
     */
    public function suscribir(FrioSuscriptor $suscriptor): ?FrioSuscriptor
    {
        $campania = $this->campania();

        if ($campania === null) {
            return null;
        }

        $existente = FrioSuscriptor::where('campania_id', $campania->id)
            ->where('contacto_id', $suscriptor->contacto_id)
            ->first();

        if ($existente !== null) {
            return $existente;
        }

        return FrioSuscriptor::create([
            'campania_id' => $campania->id,
            'entidad_id' => $suscriptor->entidad_id,
            'contacto_id' => $suscriptor->contacto_id,
            'tipo_destinatario' => $suscriptor->tipo_destinatario,
            'base_legal' => $suscriptor->base_legal,
            // The click IS the authorization.
            'autorizacion_estado' => FrioSuscriptor::AUTORIZACION_AUTORIZADO,
            'estado' => FrioSuscriptor::ESTADO_ACTIVO,
            // The group is what dates the next digest: without it, the
            // engine would leave the next send empty and the bulletin
            // would be a single mail.
            'grupo_id' => $this->grupoActual($campania)->id,
            // The first digest is the one that applies (the engine takes it
            // when there is no next step yet).
            'proximo_paso_id' => null,
            'proximo_envio_at' => now(),
            'envios_total' => 0,
        ]);
    }

    /**
     * The group of the people who joined the bulletin this week.
     *
     * The group is what dates the digests: the next one is the start of
     * the group plus the wait of the step, counted in WORKING days.
     */
    private function grupoActual(FrioCampania $campania): FrioGrupo
    {
        $ultimo = FrioGrupo::where('campania_id', $campania->id)
            ->orderBy('inicio_at', 'desc')
            ->orderBy('numero', 'desc')
            ->first();

        // A group older than two weeks is done (its digests went out).
        if ($ultimo !== null && $ultimo->inicio_at->greaterThanOrEqualTo(now()->subDays(14))) {
            return $ultimo;
        }

        return FrioGrupo::create([
            'campania_id' => $campania->id,
            'numero' => ((int) ($ultimo?->numero ?? 0)) + 1,
            'inicio_at' => now()->startOfDay(),
            'estado' => 'activo',
        ]);
    }

    /**
     * The first digest of the bulletin.
     */
    public function primerPaso(): ?FrioPaso
    {
        $campania = $this->campania();

        if ($campania === null) {
            return null;
        }

        return FrioPaso::where('campania_id', $campania->id)
            ->where('estado', FrioPaso::ESTADO_APROBADO)
            ->orderBy('orden')
            ->first();
    }
}
