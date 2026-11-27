<?php

namespace App\Frio\Services;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioSuscriptor;
use App\Models\Entidad;
use Modules\CRM\Models\Contacto;
use Modules\CRM\Models\Oportunidad;
use Modules\CRM\Models\PipelineEtapa;

/**
 * The events of the TIS funnel (the digital diagnostic).
 *
 * The diagnostic is where the CONSENT happens: whoever registers there
 * accepted to be contacted. It is also the best way to know WHICH company
 * is behind an email: the test asks for the tax id, and the tax id is the
 * key of the company in the directory.
 *
 * So an event of the funnel does three things:
 *
 *   1. It identifies the company (by tax id, and by email as a fallback).
 *   2. It marks the permission as given (the registration IS the consent).
 *   3. It records the event and moves the company to the stage of the
 *      pipeline ("se registró al diagnóstico").
 */
class ProcesarEventoFunnelService
{
    /**
     * The stage the company lands on when it registers for the diagnostic.
     */
    public const ETAPA_REGISTRO = 'Se registro al diagnostico';

    /**
     * Handles an event of the funnel.
     *
     * @param  array<string, mixed>  $datos  the 'datos' of the payload
     * @return array<string, mixed> what happened (for the answer)
     */
    public function procesar(string $evento, array $datos): array
    {
        if ($evento !== 'funnel.test_completado') {
            return ['procesado' => false, 'motivo' => 'evento sin efecto en las campañas'];
        }

        $lead = $datos['lead'] ?? [];
        $email = mb_strtolower(trim((string) ($lead['email'] ?? '')));
        $nit = $this->soloDigitos((string) ($lead['nit'] ?? ''));
        $nombreEmpresa = trim((string) ($lead['empresa'] ?? ''));

        if ($email === '' && $nit === '') {
            return ['procesado' => false, 'motivo' => 'el evento no trae ni correo ni NIT'];
        }

        $entidad = $this->resolverEntidad($nit, $email, $nombreEmpresa);

        if ($entidad === null) {
            return ['procesado' => false, 'motivo' => 'la empresa no esta en el directorio'];
        }

        $suscriptor = $this->resolverSuscriptor($entidad, $email);

        if ($suscriptor === null) {
            return ['procesado' => false, 'motivo' => 'la empresa no esta en la campaña'];
        }

        // The registration IS the permission: the sequence may continue.
        if ($suscriptor->autorizacion_estado === FrioSuscriptor::AUTORIZACION_PENDIENTE) {
            $suscriptor->autorizacion_estado = FrioSuscriptor::AUTORIZACION_AUTORIZADO;
        }

        $suscriptor->estado = FrioSuscriptor::ESTADO_ACTIVO;
        $suscriptor->save();

        FrioEvento::create([
            'campania_id' => $suscriptor->campania_id,
            'suscriptor_id' => $suscriptor->id,
            'entidad_id' => $entidad->id,
            'evento' => FrioEvento::DIAGNOSTICO,
            'ts' => now(),
            'meta' => [
                'score' => $datos['datos']['score'] ?? null,
                'origen' => 'funnel.test_completado',
            ],
        ]);

        $this->moverEtapa($suscriptor);

        return [
            'procesado' => true,
            'entidad_id' => $entidad->id,
            'suscriptor_id' => $suscriptor->id,
        ];
    }

    /**
     * The company behind the registration.
     *
     * The tax id first (it is the key of the directory), the email as a
     * fallback (the contact of the company).
     */
    private function resolverEntidad(string $nit, string $email, string $nombreEmpresa): ?Entidad
    {
        if ($nit !== '') {
            $entidad = Entidad::where(function ($query) use ($nit) {
                $query->where('nit', $nit)
                    ->orWhere('identificacion', $nit)
                    ->orWhereIn('identificacion', array_filter([
                        $nit,
                        $this->soloDigitos(substr($nit, 0, 9)),
                    ]));
            })->first();

            if ($entidad !== null) {
                return $entidad;
            }
        }

        if ($email !== '') {
            $contacto = Contacto::whereRaw('LOWER(email_contacto) = ?', [$email])->first();

            if ($contacto !== null) {
                return Entidad::find($contacto->entidad_id);
            }
        }

        return null;
    }

    /**
     * The subscriber of the company in the campaign.
     */
    private function resolverSuscriptor(Entidad $entidad, string $email): ?FrioSuscriptor
    {
        $suscriptor = FrioSuscriptor::where('entidad_id', $entidad->id)->first();

        if ($suscriptor !== null) {
            return $suscriptor;
        }

        if ($email === '') {
            return null;
        }

        $contacto = Contacto::whereRaw('LOWER(email_contacto) = ?', [$email])->first();

        if ($contacto === null) {
            return null;
        }

        return FrioSuscriptor::where('contacto_id', $contacto->id)->first();
    }

    /**
     * Moves the company to the stage of the registration.
     */
    private function moverEtapa(FrioSuscriptor $suscriptor): void
    {
        $campania = FrioCampania::find($suscriptor->campania_id);

        if ($campania === null || $campania->pipeline_id === null) {
            return;
        }

        $etapa = PipelineEtapa::where('pipeline_id', $campania->pipeline_id)
            ->where('nombre', self::ETAPA_REGISTRO)
            ->first();

        if ($etapa === null) {
            return;
        }

        $oportunidad = Oportunidad::where('entidad_id', $suscriptor->entidad_id)
            ->where('pipeline_id', $campania->pipeline_id)
            ->orderByDesc('id')
            ->first();

        if ($oportunidad === null) {
            return;
        }

        if ((int) $oportunidad->pipeline_etapa_id === (int) $etapa->id) {
            return;
        }

        $oportunidad->pipeline_etapa_id = $etapa->id;
        $oportunidad->save();
    }

    private function soloDigitos(string $valor): string
    {
        return preg_replace('/\D/', '', $valor) ?? '';
    }
}
