<?php

namespace App\Frio\Services;

use App\Frio\Models\EmailRebote;
use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioSuscriptor;
use Illuminate\Support\Facades\DB;

/**
 * La audiencia de una campana en frio, calculada por criterios.
 *
 * La columna `criterios` de la campana existia desde el principio (la campana de TIS ya
 * traia los suyos: bandas, area_tic, personas naturales) pero NADIE la leia: la audiencia
 * era una lista materializada a mano y no se podia recalcular. Con las etiquetas del
 * programa, la audiencia TIENE que poder volver a salir de los criterios: "los que
 * hicieron el test y no han reservado" es un segmento, no una lista.
 *
 * Criterios soportados:
 *   - `etiquetas`                 : el contacto tiene TODAS estas etiquetas (el segmento).
 *   - `excluir_etiquetas`         : el contacto NO tiene ninguna de estas (la exclusion:
 *                                   quien ya reservo sale de la lista de seguimiento).
 *   - `area_tic`                  : el area de la entidad esta en esta lista (criterio viejo).
 *   - `excluir_personas_naturales`: la entidad no es una persona natural (criterio viejo).
 *
 * La base legal de cada contacto sale de por que lo tenemos:
 *   - registro del test  -> el registro ES el consentimiento (`registro_test_liderazgo`).
 *   - pidio cotizacion   -> nos lo pidio a el (`b2b_institucional`).
 *   - registro publico   -> hay que pedir autorizacion en el primer correo.
 */
class AudienciaFrioService
{
    /** Base legal: la persona se registro en el test (el registro es el consentimiento). */
    public const BASE_TEST = 'registro_test_liderazgo';

    /** Base legal: la empresa nos pidio una cotizacion. */
    public const BASE_COTIZACION = 'b2b_institucional';

    /** Base legal: persona natural del registro publico (hay que pedir autorizacion). */
    public const BASE_REGISTRO_PUBLICO = 'persona_natural_registro_publico';

    /**
     * Los criterios de la campana, ya parseados.
     *
     * @return array<string, mixed>
     */
    public function criterios(FrioCampania $campania): array
    {
        $criterios = $campania->criterios;

        if (is_string($criterios)) {
            $criterios = json_decode($criterios, true);
        }

        return is_array($criterios) ? $criterios : [];
    }

    /**
     * Los contactos de la audiencia, con su base legal.
     *
     * @return array<int, array<string, mixed>>
     */
    public function contactos(FrioCampania $campania): array
    {
        $criterios = $this->criterios($campania);

        $etiquetas         = array_values(array_filter((array) ($criterios['etiquetas'] ?? [])));
        $excluirEtiquetas  = array_values(array_filter((array) ($criterios['excluir_etiquetas'] ?? [])));
        $areas             = array_values(array_filter((array) ($criterios['area_tic'] ?? [])));
        $sinPersonas       = ! empty($criterios['excluir_personas_naturales']);
        $soloCotizaciones  = ! empty($criterios['solo_cotizaciones']);

        if ($etiquetas === [] && $excluirEtiquetas === [] && $areas === [] && ! $sinPersonas && ! $soloCotizaciones) {
            return [];
        }

        $contactoIds = [];

        // La audiencia fria: la persona que nos pidio la cotizacion MAS RECIENTE de cada
        // empresa (uno por empresa: la empresa es la cuenta, no la persona). Solo de la
        // linea de la campana: si no, se cuelan las cotizaciones de TIS.
        if ($soloCotizaciones) {
            $linea = trim((string) $campania->marca);

            $filas = DB::table('oportunidad as o')
                ->join('contacto as c', 'c.id', '=', 'o.contacto_id')
                ->whereNull('o.deleted_at')
                ->whereNull('c.deleted_at')
                ->whereNotNull('c.email_contacto')
                ->where('c.email_contacto', '<>', '')
                ->when($linea !== '', fn ($q) => $q->where('o.linea_negocio', $linea))
                ->whereRaw(
                    'o.id = (select o2.id from oportunidad o2 where o2.entidad_id = o.entidad_id '
                    . 'and o2.deleted_at is null and o2.linea_negocio = o.linea_negocio '
                    . 'order by o2.fecha desc, o2.id desc limit 1)'
                )
                ->get(['c.id as contacto_id', 'c.email_contacto', 'o.id as oportunidad_id', 'o.fecha']);

            // Un correo = un destinatario: el mismo correo puede cotizar para varias
            // empresas (el consultor que pide por varios clientes). Se queda con la
            // cotizacion MAS RECIENTE: una empresa, una persona, un correo.
            $porCorreo = [];

            foreach ($filas as $fila) {
                $clave = mb_strtolower(trim((string) $fila->email_contacto));
                if ($clave === '') {
                    continue;
                }

                $actual = $porCorreo[$clave] ?? null;

                if ($actual === null
                    || (string) $fila->fecha > (string) $actual->fecha
                    || ((string) $fila->fecha === (string) $actual->fecha
                        && (int) $fila->oportunidad_id > (int) $actual->oportunidad_id)
                ) {
                    $porCorreo[$clave] = $fila;
                }
            }

            $contactoIds = array_values(array_map(
                static fn ($fila) => (int) $fila->contacto_id,
                $porCorreo
            ));
        }

        if ($etiquetas !== []) {
            $conEtiquetas = DB::table('contacto as c')
                ->join('contacto_etiqueta as ce', 'ce.contacto_id', '=', 'c.id')
                ->join('etiquetas as e', 'e.id', '=', 'ce.etiqueta_id')
                ->whereNull('c.deleted_at')
                ->whereNull('e.deleted_at')
                ->whereIn('e.nombre', $etiquetas)
                ->groupBy('c.id')
                ->havingRaw('COUNT(DISTINCT e.nombre) = ?', [count($etiquetas)])
                ->pluck('c.id')
                ->all();

            $contactoIds = $soloCotizaciones
                ? array_values(array_intersect($contactoIds, $conEtiquetas))
                : $conEtiquetas;
        }

        if ($excluirEtiquetas !== []) {
            $excluidos = DB::table('contacto_etiqueta as ce')
                ->join('etiquetas as e', 'e.id', '=', 'ce.etiqueta_id')
                ->whereNull('e.deleted_at')
                ->whereIn('e.nombre', $excluirEtiquetas)
                ->pluck('ce.contacto_id')
                ->all();

            $contactoIds = array_values(array_diff($contactoIds, $excluidos));
        }

        if ($contactoIds === []) {
            return [];
        }

        $contactos = DB::table('contacto')
            ->whereNull('deleted_at')
            ->whereIn('id', $contactoIds)
            ->get(['id', 'entidad_id']);

        if ($areas !== [] || $sinPersonas) {
            $entidadIds = $contactos->pluck('entidad_id')->filter()->unique()->values()->all();

            $entidades = $entidadIds === []
                ? collect()
                : DB::table('entidad')
                    ->whereNull('deleted_at')
                    ->whereIn('id', $entidadIds)
                    ->get(['id', 'tipo_persona', 'area_tic']);

            $permitidas = $entidades->filter(function ($entidad) use ($areas, $sinPersonas) {
                if ($sinPersonas && strtolower((string) $entidad->tipo_persona) === 'natural') {
                    return false;
                }
                if ($areas === []) {
                    return true;
                }
                $area = (string) ($entidad->area_tic ?? '');
                $area = $area !== '' ? $area : 'desconocido';

                return in_array($area, $areas, true);
            })->pluck('id')->all();

            $contactos = $contactos->filter(fn ($contacto) => in_array((int) $contacto->entidad_id, $permitidas, true))->values();
        }

        $entidades = DB::table('entidad')
            ->whereNull('deleted_at')
            ->whereIn('id', $contactos->pluck('entidad_id')->filter()->unique()->values()->all())
            ->get(['id', 'tipo_persona', 'linea_negocio'])
            ->keyBy('id');

        $conCotizacion = DB::table('oportunidad')
            ->whereNull('deleted_at')
            ->whereIn('entidad_id', $entidades->keys()->all())
            ->distinct()
            ->pluck('entidad_id')
            ->flip()
            ->all();

        $audiencia = [];

        foreach ($contactos as $contacto) {
            $entidad    = $entidades->get($contacto->entidad_id);
            $esNatural  = $entidad !== null && strtolower((string) $entidad->tipo_persona) === 'natural';

            if ($esNatural) {
                $tipoDestinatario = 'persona_natural';
                $baseLegal        = self::BASE_REGISTRO_PUBLICO;
                $autorizacion     = FrioSuscriptor::AUTORIZACION_PENDIENTE;
                $motivo           = 'Registro publico de autoevaluacion: hay que pedir autorizacion.';
            } elseif (isset($conCotizacion[(int) $contacto->entidad_id])) {
                $tipoDestinatario = 'institucional';
                $baseLegal        = self::BASE_COTIZACION;
                $autorizacion     = FrioSuscriptor::AUTORIZACION_AUTORIZADO;
                $motivo           = 'La empresa nos pidio una cotizacion: podemos escribirle.';
            } else {
                $tipoDestinatario = 'institucional';
                $baseLegal        = self::BASE_TEST;
                $autorizacion     = FrioSuscriptor::AUTORIZACION_AUTORIZADO;
                $motivo           = 'Se registro en el test de liderazgo: el registro es el consentimiento.';
            }

            $audiencia[] = [
                'contacto_id'        => (int) $contacto->id,
                'entidad_id'         => (int) $contacto->entidad_id,
                'tipo_destinatario'  => $tipoDestinatario,
                'base_legal'         => $baseLegal,
                'autorizacion_estado' => $autorizacion,
                'motivo_clasificacion' => $motivo,
            ];
        }

        return $audiencia;
    }

    /**
     * Proyecta la audiencia: deja un suscriptor por contacto (idempotente).
     *
     * Con `$purgar` ademas saca de la campana a los suscriptores que ya no estan en la
     * audiencia (solo los que no han recibido nada: jamas se borra a quien ya se le escribio).
     *
     * @return array<string, int>
     */
    public function proyectar(FrioCampania $campania, bool $purgar = false): array
    {
        $nuevos     = 0;
        $existentes = 0;

        $audiencia = $this->contactos($campania);

        // Un buzon que ya reboto no se vuelve a escribir: el suscriptor nace (o queda)
        // excluido en la campana. El rebote es del correo, no de la campana.
        $correos = DB::table('contacto')
            ->whereIn('id', array_column($audiencia, 'contacto_id'))
            ->pluck('email_contacto', 'id');

        $rebotados = EmailRebote::query()
            ->whereIn('email', $correos->map(fn ($e) => EmailRebote::normalizar((string) $e))->unique()->values()->all())
            ->get(['email', 'codigo'])
            ->keyBy('email');

        foreach ($audiencia as $contacto) {
            $correo = EmailRebote::normalizar((string) ($correos->get($contacto['contacto_id']) ?? ''));
            $rebote = $correo !== '' ? $rebotados->get($correo) : null;

            $exclusion = $rebote !== null
                ? ['excluido' => true, 'excluido_motivo' => 'El buzon no existe (' . ($rebote->codigo ?: 'rebote') . ')']
                : [];

            $suscriptor = FrioSuscriptor::where('campania_id', $campania->id)
                ->where('contacto_id', $contacto['contacto_id'])
                ->first();

            if ($suscriptor !== null) {
                $suscriptor->fill(array_merge([
                    'entidad_id'          => $contacto['entidad_id'],
                    'tipo_destinatario'   => $contacto['tipo_destinatario'],
                    'base_legal'          => $contacto['base_legal'],
                    'autorizacion_estado' => $contacto['autorizacion_estado'],
                    'motivo_clasificacion' => $contacto['motivo_clasificacion'],
                ], $exclusion, ['updated_at' => now()]))->save();
                $existentes++;
                continue;
            }

            FrioSuscriptor::create(array_merge($contacto, $exclusion, [
                'campania_id' => $campania->id,
                'estado'      => FrioSuscriptor::ESTADO_ACTIVO,
            ]));
            $nuevos++;
        }

        $eliminados = 0;

        if ($purgar && $this->criterios($campania) !== []) {
            $enAudiencia = array_column($audiencia, 'contacto_id');

            $eliminados = FrioSuscriptor::where('campania_id', $campania->id)
                ->where('envios_total', 0)
                ->whereNull('ultimo_envio_at')
                ->when($enAudiencia !== [], fn ($q) => $q->whereNotIn('contacto_id', $enAudiencia))
                ->delete();
        }

        return ['nuevos' => $nuevos, 'existentes' => $existentes, 'eliminados' => $eliminados];
    }
}
