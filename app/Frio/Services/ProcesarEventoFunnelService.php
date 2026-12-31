<?php

namespace App\Frio\Services;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioSuscriptor;
use App\Models\Entidad;
use Modules\CRM\Models\Contacto;
use Modules\CRM\Models\Etiqueta;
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
 * So an event of the funnel does four things:
 *
 *   1. It identifies the company (by tax id, and by email as a fallback) and,
 *      when the company is not in the directory yet, CREATES it: a lead that
 *      nobody knows about is a lead nobody calls.
 *   2. It identifies the person (by email) and CREATES the contact when the
 *      company did not have it, or UPDATES it with what the registration
 *      brought (phone, cargo).
 *   3. It MARKS the contact: the source, the score and the tags (the test
 *      and the route it assigned). The mark is what makes the list
 *      segmentable later.
 *   4. It marks the permission as given (the registration IS the consent)
 *      and moves the company along the pipeline, when the company is in a
 *      campaign.
 */
class ProcesarEventoFunnelService
{
    /**
     * The stage the company lands on when it registers for the diagnostic.
     */
    public const ETAPA_REGISTRO = 'Se registro al diagnostico';

    /**
     * The stage the company lands on when it reserves a place.
     */
    public const ETAPA_RESERVA = 'Reservó el lugar';

    /**
     * The tag that says "this person registered for the test".
     */
    public const ETIQUETA_TEST = 'Test de Liderazgo';

    /**
     * The tag that says "this person is in the program but has not reserved yet".
     *
     * It is the PRIORITY tag: of the people who registered, this is the list to call
     * first. When the reservation lands, the CRM adds ETIQUETA_RESERVA and removes this
     * one: the priority moves instead of being recomputed by hand.
     */
    public const ETIQUETA_HIZO_TEST = 'Hizo el test';

    /**
     * The tag that says "this person reserved a place".
     */
    public const ETIQUETA_RESERVA = 'Reservó el lugar';

    /**
     * Handles an event of the funnel.
     *
     * @param  array<string, mixed>  $datos  the 'datos' of the payload
     * @return array<string, mixed> what happened (for the answer)
     */
    public function procesar(string $evento, array $datos): array
    {
        if ($evento === 'funnel.test_completado') {
            return $this->procesarTest($datos);
        }

        if ($evento === 'funnel.reserva_creada') {
            return $this->procesarReserva($datos);
        }

        return ['procesado' => false, 'motivo' => 'evento sin efecto en las campañas'];
    }

    /**
     * The registration for the test: the person enters the program.
     *
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private function procesarTest(array $datos): array
    {
        $lead  = (array) ($datos['lead'] ?? []);
        $extra = (array) ($datos['datos'] ?? []);

        $email         = mb_strtolower(trim((string) ($lead['email'] ?? '')));
        $nit           = $this->soloDigitos((string) ($lead['nit'] ?? ''));
        $nombreEmpresa = trim((string) ($lead['empresa'] ?? ''));
        $nombre        = trim((string) ($lead['nombre'] ?? ''));
        $telefono      = trim((string) ($lead['telefono'] ?? ''));
        $cargo         = trim((string) ($lead['cargo'] ?? ''));

        $ruta      = trim((string) ($extra['ruta'] ?? ''));
        $cuadrante = trim((string) ($extra['cuadrante'] ?? ''));
        $origen    = trim((string) ($extra['origen'] ?? '')) ?: 'funnel';
        $score     = $extra['score'] ?? null;
        $entryId   = $extra['entry_id'] ?? null;

        if ($email === '' && $nombreEmpresa === '') {
            return ['procesado' => false, 'motivo' => 'el evento no trae ni correo ni empresa'];
        }

        // 1. La empresa: se resuelve en el directorio o se crea.
        [$entidad, $empresaCreada] = $this->resolverOCrearEntidad($nit, $email, $nombreEmpresa);

        // 2. La persona: se resuelve por correo o se crea en esa empresa.
        [$contacto, $contactoCreado] = $this->resolverOCrearContacto(
            $entidad,
            $email,
            $nombre,
            $telefono,
            $cargo
        );

        if ($contacto === null) {
            return [
                'procesado' => false,
                'motivo' => 'el evento no trae correo para identificar a la persona',
                'entidad_id' => $entidad->id,
            ];
        }

        // 3. La marcación: de donde sale la segmentación de la campaña.
        $marcas = $this->marcar($contacto, $ruta, $cuadrante, $score, $entryId, $origen);

        // 4. Lo de siempre, si la empresa está en una campaña.
        $suscriptor = $this->resolverSuscriptor($entidad, $email);

        if ($suscriptor === null) {
            return [
                'procesado' => true,
                'entidad_id' => $entidad->id,
                'contacto_id' => $contacto->id,
                'empresa' => $empresaCreada ? 'creada' : 'actualizada',
                'contacto' => $contactoCreado ? 'creado' : 'actualizado',
                'marcas' => $marcas,
                'campania' => false,
            ];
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
                'score' => $score,
                'origen' => 'funnel.test_completado',
            ],
        ]);

        $this->moverEtapa($suscriptor);

        return [
            'procesado' => true,
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'suscriptor_id' => $suscriptor->id,
            'empresa' => $empresaCreada ? 'creada' : 'actualizada',
            'contacto' => $contactoCreado ? 'creado' : 'actualizado',
            'marcas' => $marcas,
            'campania' => true,
        ];
    }

    /**
     * The reservation: the person reserved a place in the program.
     *
     * The mark moves: the reservation adds ETIQUETA_RESERVA and takes ETIQUETA_HIZO_TEST
     * away (the priority follows the person, it is not recomputed by hand). The segment
     * (Test de Liderazgo, Ruta X) stays: it is a fact that does not change.
     *
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private function procesarReserva(array $datos): array
    {
        $lead  = (array) ($datos['lead'] ?? []);
        $extra = (array) ($datos['datos'] ?? []);

        $email         = mb_strtolower(trim((string) ($lead['email'] ?? '')));
        $nit           = $this->soloDigitos((string) ($lead['nit'] ?? ''));
        $nombreEmpresa = trim((string) ($lead['empresa'] ?? ''));
        $nombre        = trim((string) ($lead['nombre'] ?? ''));
        $telefono      = trim((string) ($lead['telefono'] ?? ''));
        $cargo         = trim((string) ($lead['cargo'] ?? ''));
        $origen        = trim((string) ($extra['origen'] ?? '')) ?: 'reserva-test-liderazgo';

        if ($email === '' && $nombreEmpresa === '') {
            return ['procesado' => false, 'motivo' => 'el evento no trae ni correo ni empresa'];
        }

        [$entidad, $empresaCreada] = $this->resolverOCrearEntidad($nit, $email, $nombreEmpresa);
        [$contacto, $contactoCreado] = $this->resolverOCrearContacto(
            $entidad,
            $email,
            $nombre,
            $telefono,
            $cargo
        );

        if ($contacto === null) {
            return [
                'procesado' => false,
                'motivo' => 'el evento no trae correo para identificar a la persona',
                'entidad_id' => $entidad->id,
            ];
        }

        $marcas = $this->marcarReserva($contacto, $extra, $origen);

        $suscriptor = $this->resolverSuscriptor($entidad, $email);

        if ($suscriptor === null) {
            return [
                'procesado' => true,
                'entidad_id' => $entidad->id,
                'contacto_id' => $contacto->id,
                'empresa' => $empresaCreada ? 'creada' : 'actualizada',
                'contacto_estado' => $contactoCreado ? 'creado' : 'actualizado',
                'marcas' => $marcas,
                'campania' => false,
            ];
        }

        if ($suscriptor->autorizacion_estado === FrioSuscriptor::AUTORIZACION_PENDIENTE) {
            $suscriptor->autorizacion_estado = FrioSuscriptor::AUTORIZACION_AUTORIZADO;
        }

        $suscriptor->estado = FrioSuscriptor::ESTADO_ACTIVO;
        $suscriptor->save();

        FrioEvento::create([
            'campania_id' => $suscriptor->campania_id,
            'suscriptor_id' => $suscriptor->id,
            'entidad_id' => $entidad->id,
            'evento' => FrioEvento::AGENDA,
            'ts' => now(),
            'meta' => [
                'origen' => 'funnel.reserva_creada',
                'entry_id' => $extra['entry_id'] ?? null,
            ],
        ]);

        $this->moverEtapa($suscriptor, self::ETAPA_RESERVA);

        return [
            'procesado' => true,
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'suscriptor_id' => $suscriptor->id,
            'empresa' => $empresaCreada ? 'creada' : 'actualizada',
            'contacto_estado' => $contactoCreado ? 'creado' : 'actualizado',
            'marcas' => $marcas,
            'campania' => true,
        ];
    }

    /**
     * The mark of the reservation: the reservation tag goes in, the priority tag goes out.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function marcarReserva(Contacto $contacto, array $extra, string $origen): array
    {
        $cambios = [];

        if ((string) ($contacto->fuente ?? '') === '') {
            $cambios['fuente'] = $origen;
        }

        $datos = (array) ($contacto->diagnostico_data ?? []);
        $reserva = (array) ($datos['reserva'] ?? []);
        $reserva['entry_id'] = $extra['entry_id'] ?? ($reserva['entry_id'] ?? null);
        $reserva['que_quiere_resolver'] = trim((string) ($extra['que_quiere_resolver'] ?? ($reserva['que_quiere_resolver'] ?? '')));
        $reserva['acepta_contacto'] = (bool) ($extra['acepta_contacto'] ?? ($reserva['acepta_contacto'] ?? false));
        $reserva['fecha'] = now()->toIso8601String();
        $datos['reserva'] = $reserva;
        $cambios['diagnostico_data'] = $datos;

        $contacto->fill($cambios);
        $contacto->save();

        $etiqueta = Etiqueta::firstOrCreate(
            ['nombre' => self::ETIQUETA_RESERVA],
            ['estado' => 'Activo']
        );
        $contacto->etiquetas()->syncWithoutDetaching([$etiqueta->id]);

        $hizoTest = Etiqueta::where('nombre', self::ETIQUETA_HIZO_TEST)->first();
        if ($hizoTest !== null) {
            $contacto->etiquetas()->detach($hizoTest->id);
        }

        return [
            'etiquetas' => [self::ETIQUETA_RESERVA],
            'quitadas' => [self::ETIQUETA_HIZO_TEST],
        ];
    }

    /**
     * The company behind the registration: the one in the directory, or a new one.
     *
     * The tax id first (it is the key of the directory), then the email (the contact
     * of the company), then the domain and the name. When nothing matches, the company
     * is CREATED.
     *
     * @return array{0: Entidad, 1: bool} the company and whether it was created
     */
    private function resolverOCrearEntidad(string $nit, string $email, string $nombreEmpresa): array
    {
        $entidad = $this->resolverEntidad($nit, $email, $nombreEmpresa);

        if ($entidad !== null) {
            $this->completarEntidad($entidad, $nit);

            return [$entidad, false];
        }

        $dominio = $this->dominioDelEmail($email);

        $entidad = Entidad::where(function ($query) use ($nombreEmpresa, $dominio) {
            if ($nombreEmpresa !== '') {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereRaw('LOWER(nombre) = ?', [mb_strtolower($nombreEmpresa)]);
            }

            if ($dominio !== '') {
                $query->orWhereRaw('LOWER(dominio) = ?', [mb_strtolower($dominio)]);
            }
        })->first();

        if ($entidad !== null) {
            $this->completarEntidad($entidad, $nit);

            return [$entidad, false];
        }

        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => $nit !== '' ? 'NIT' : null,
            'identificacion' => $nit !== '' ? $nit : null,
            'nit' => $nit !== '' ? $nit : null,
            'nombre' => $nombreEmpresa !== '' ? $nombreEmpresa : ($dominio !== '' ? $dominio : 'Sin nombre'),
            'dominio' => $dominio !== '' ? $dominio : null,
            'email' => $email !== '' ? $email : null,
            'estado' => 'Prospecto',
            'linea_negocio' => 'Deseguridad',
            'fuente_enriquecimiento' => 'funnel.test_completado',
        ]);

        return [$entidad, true];
    }

    /**
     * Fills in what the registration knows and the directory did not.
     */
    private function completarEntidad(Entidad $entidad, string $nit): void
    {
        if ($nit === '') {
            return;
        }

        if ((string) ($entidad->nit ?? '') !== '' || (string) ($entidad->identificacion ?? '') !== '') {
            return;
        }

        $entidad->fill([
            'nit' => $nit,
            'identificacion' => $nit,
            'tipo_id' => 'NIT',
        ]);
        $entidad->save();
    }

    /**
     * The person: the contact of that email, or a new one in that company.
     *
     * @return array{0: Contacto|null, 1: bool} the contact and whether it was created
     */
    private function resolverOCrearContacto(
        Entidad $entidad,
        string $email,
        string $nombre,
        string $telefono,
        string $cargo = ''
    ): array {
        if ($email === '') {
            return [null, false];
        }

        $contacto = Contacto::whereRaw('LOWER(email_contacto) = ?', [$email])->first();

        if ($contacto !== null) {
            $cambios = [];

            if ((int) ($contacto->entidad_id ?? 0) === 0) {
                $cambios['entidad_id'] = $entidad->id;
            }
            if ((string) ($contacto->tel_contacto ?? '') === '' && (string) ($contacto->movil ?? '') === '' && $telefono !== '') {
                $cambios['tel_contacto'] = $telefono;
            }
            if ((string) ($contacto->cargo ?? '') === '' && $cargo !== '') {
                $cambios['cargo'] = $cargo;
            }
            if ((string) ($contacto->nombres ?? '') === '' && $nombre !== '') {
                [$nombres, $apellidos] = $this->partirNombre($nombre);
                $cambios['nombres'] = $nombres;
                $cambios['apellidos'] = $apellidos;
            }

            if ($cambios !== []) {
                $contacto->fill($cambios);
                $contacto->save();
            }

            return [$contacto, false];
        }

        [$nombres, $apellidos] = $this->partirNombre($nombre);

        $contacto = Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'email_contacto' => $email,
            'tel_contacto' => $telefono !== '' ? $telefono : null,
            'cargo' => $cargo !== '' ? $cargo : null,
            'estado' => 'Activo',
        ]);

        return [$contacto, true];
    }

    /**
     * The mark: what makes the contact segmentable later.
     *
     * @return array<string, mixed> what was marked
     */
    private function marcar(
        Contacto $contacto,
        string $ruta,
        string $cuadrante,
        mixed $score,
        mixed $entryId,
        string $origen
    ): array {
        $cambios = [];

        if ((string) ($contacto->fuente ?? '') === '') {
            $cambios['fuente'] = $origen;
        }
        if ($score !== null && (int) $contacto->score === 0) {
            $cambios['score'] = (int) $score;
        }

        $datos = (array) ($contacto->diagnostico_data ?? []);
        $datos['ruta'] = $ruta !== '' ? $ruta : ($datos['ruta'] ?? null);
        $datos['cuadrante'] = $cuadrante !== '' ? $cuadrante : ($datos['cuadrante'] ?? null);
        $datos['score'] = $score !== null ? (int) $score : ($datos['score'] ?? null);
        $datos['entry_id'] = $entryId !== null ? (int) $entryId : ($datos['entry_id'] ?? null);
        $datos['origen'] = $origen;
        $datos['actualizado_at'] = now()->toIso8601String();
        $cambios['diagnostico_data'] = $datos;

        $contacto->fill($cambios);
        $contacto->save();

        // Las etiquetas: el programa (segmento) y el estado (prioridad).
        $etiquetas = [self::ETIQUETA_TEST, self::ETIQUETA_HIZO_TEST];
        if ($ruta !== '') {
            $etiquetas[] = 'Ruta ' . strtoupper($ruta);
        }

        foreach ($etiquetas as $nombre) {
            $etiqueta = Etiqueta::firstOrCreate(
                ['nombre' => $nombre],
                ['estado' => 'Activo']
            );

            $contacto->etiquetas()->syncWithoutDetaching([$etiqueta->id]);
        }

        return [
            'fuente' => (string) ($contacto->fuente ?? ''),
            'score' => (int) ($contacto->score ?? 0),
            'ruta' => $ruta,
            'cuadrante' => $cuadrante,
            'etiquetas' => $etiquetas,
        ];
    }

    /**
     * The domain of a corporate email (empty for the free mailboxes).
     */
    private function dominioDelEmail(string $email): string
    {
        if ($email === '' || !str_contains($email, '@')) {
            return '';
        }

        $dominio = mb_strtolower(substr($email, strpos($email, '@') + 1));

        $gratuitos = [
            'gmail.com', 'hotmail.com', 'outlook.com', 'yahoo.com', 'live.com',
            'icloud.com', 'me.com', 'protonmail.com', 'proton.me', 'aol.com',
        ];

        return in_array($dominio, $gratuitos, true) ? '' : $dominio;
    }

    /**
     * Splits a full name into names and surnames (the CRM keeps them apart).
     *
     * @return array{0: string, 1: string}
     */
    private function partirNombre(string $nombre): array
    {
        $partes = preg_split('/\s+/u', trim($nombre)) ?: [];
        $partes = array_values(array_filter($partes, static fn ($parte) => $parte !== ''));

        if ($partes === []) {
            return ['', ''];
        }

        $nombres = array_shift($partes);

        return [$nombres, implode(' ', $partes)];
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
     * Moves the company to the stage of the registration or of the reservation.
     */
    private function moverEtapa(FrioSuscriptor $suscriptor, string $nombreEtapa = self::ETAPA_REGISTRO): void
    {
        $campania = FrioCampania::find($suscriptor->campania_id);

        if ($campania === null || $campania->pipeline_id === null) {
            return;
        }

        $etapa = PipelineEtapa::where('pipeline_id', $campania->pipeline_id)
            ->where('nombre', $nombreEtapa)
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
