<?php

namespace App\Console\Commands;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\ClasificarDestinatarioService;
use App\Frio\Services\ReboteService;
use App\Frio\Services\CrearOportunidadFrioService;
use App\Models\Entidad;
use Illuminate\Console\Command;
use Modules\CRM\Models\Contacto;
use Modules\CRM\Models\Oportunidad;

/**
 * Subscribes the prospects that are ALREADY in the CRM to the cold contact
 * pipeline.
 *
 * They are not new leads: they are the companies that already subscribed to
 * deseguridad (which is part of tecnoinnsoft), so they are already known to
 * the business. Being known is NOT the same as being a client: the campaign
 * only claims a prior commercial relationship when the entity really is one
 * (a client). A prospect that lives in the CRM is a B2B prospect, and that
 * is what its classification says.
 */
class ImportFrioExistentesCommand extends Command
{
    protected $signature = 'crm:import-frio-existentes
        {--campana=TIS : The code of the campaign}
        {--linea= : Only the entities of this business line (Deseguridad, Tecnoinnsoft)}
        {--estado=Prospecto : Only the entities in this state (empty = all)}
        {--limit=0 : How many to process (0 = all)}
        {--reclasificar : Recompute the classification of the subscribers that already exist}
        {--dry-run : Report what would happen without writing anything}';

    protected $description = 'Suscribe al pipeline de contacto frío los prospectos que ya estan en el CRM';

    public function __construct(
        private readonly ClasificarDestinatarioService $clasificador,
        private readonly CrearOportunidadFrioService $creadorOportunidad,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $campania = FrioCampania::where('codigo', $this->option('campana'))->first();

        if ($campania === null) {
            $this->error('No existe la campaña con el código "'.$this->option('campana').'".');

            return self::FAILURE;
        }

        $consulta = Entidad::query();

        if ($linea = trim((string) $this->option('linea'))) {
            $consulta->where('linea_negocio', $linea);
        }

        if ($estado = trim((string) $this->option('estado'))) {
            $consulta->where('estado', $estado);
        }

        $limite = (int) $this->option('limit');
        $dryRun = (bool) $this->option('dry-run');

        // The classification of the rows that already exist is recomputed
        // with the SAME evidence the import uses. It fixes the data without
        // touching the sequence: the step, the schedule and the counters of
        // every subscriber stay exactly as they are.
        if ($this->option('reclasificar')) {
            return $this->reclasificar($campania, $dryRun);
        }

        $suscritos = 0;
        $sinContacto = 0;
        $errores = 0;

        $this->info('Suscribiendo al pipeline de contacto frío '.$campania->codigo.'...');

        $consulta->orderBy('id')->chunk(200, function ($entidades) use ($campania, $dryRun, $limite, &$suscritos, &$sinContacto, &$errores): bool {
            foreach ($entidades as $entidad) {
                if ($limite > 0 && $suscritos >= $limite) {
                    return false;
                }

                try {
                    $contacto = $this->mejorContacto($entidad);

                    if ($contacto === null) {
                        $sinContacto++;

                        continue;
                    }

                    if ($dryRun) {
                        $suscritos++;

                        continue;
                    }

                    $this->crearOportunidad($entidad, $contacto, $campania);
                    $this->suscribir($entidad, $contacto, $campania);
                    $suscritos++;
                } catch (\Throwable $e) {
                    $errores++;
                    $this->warn("  #{$entidad->id} {$entidad->nombre}: ".$e->getMessage());
                }
            }

            return true;
        });

        $this->newLine();
        $this->info("Suscritos: {$suscritos}, sin contacto con correo: {$sinContacto}, errores: {$errores}");

        return self::SUCCESS;
    }

    /**
     * The best contact of the entity: one with an email, preferring the
     * legal representative.
     */
    private function mejorContacto(Entidad $entidad): ?Contacto
    {
        $contactos = $entidad->contactos()
            ->whereNotNull('email_contacto')
            ->where('email_contacto', '<>', '')
            ->get();

        if ($contactos->isEmpty()) {
            return null;
        }

        return $contactos->sortByDesc(function (Contacto $contacto): int {
            $cargo = mb_strtolower((string) $contacto->cargo);

            if (str_contains($cargo, 'representante legal')) {
                return 2;
            }

            if (filled($contacto->movil)) {
                return 1;
            }

            return 0;
        })->first();
    }

    /**
     * The pipeline row of the cold contact: the campaign's simple code, not
     * the offer code.
     */
    private function crearOportunidad(Entidad $entidad, Contacto $contacto, FrioCampania $campania): void
    {
        if ($campania->pipeline_id === null) {
            return;
        }

        $yaExiste = Oportunidad::query()
            ->where('entidad_id', $entidad->id)
            ->where('pipeline_id', $campania->pipeline_id)
            ->where('estado', 'Activa')
            ->exists();

        if ($yaExiste) {
            return;
        }

        $this->creadorOportunidad->crear($entidad, $contacto, $campania);
    }

    private function suscribir(Entidad $entidad, Contacto $contacto, FrioCampania $campania): void
    {
        // The mailbox does not exist (a bounce said so): it does not enter
        // the audience.
        if (app(ReboteService::class)->esRebotado((string) $contacto->email_contacto)) {
            return;
        }

        $existente = FrioSuscriptor::where('campania_id', $campania->id)
            ->where('contacto_id', $contacto->id)
            ->first();

        if ($existente !== null) {
            return;
        }

        // A prior relationship only exists when the entity really is a
        // client. Being in the CRM as a prospect is not one: claiming it
        // would be a false statement about the legal basis.
        $clasificacion = $this->clasificador->clasificar(
            (string) $contacto->email_contacto,
            trim((string) $contacto->nombres.' '.(string) $contacto->apellidos),
            (string) $entidad->nombre,
            $entidad->dominio,
            $this->tieneRelacionPrevia($entidad),
            $this->esPersonaNatural($entidad),
        );

        $primerPaso = $campania->pasos()->where('tipo', 'comercial')->orderBy('orden')->first()
            ?? $campania->pasos()->orderBy('orden')->first();

        FrioSuscriptor::create([
            'campania_id' => $campania->id,
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'tipo_destinatario' => $clasificacion['tipo_destinatario'],
            'base_legal' => $clasificacion['base_legal'],
            'autorizacion_estado' => $clasificacion['autorizacion_estado'],
            'motivo_clasificacion' => $clasificacion['motivo'],
            'banda' => $this->bandaDe($entidad),
            'proximo_paso_id' => $primerPaso?->id,
            'proximo_envio_at' => $primerPaso !== null ? now() : null,
            'estado' => FrioSuscriptor::ESTADO_ACTIVO,
        ]);
    }

    private function bandaDe(Entidad $entidad): ?string
    {
        // The band of the SG-SST autoevaluation. The entity does not carry
        // the qualification (it is the register that has it), so it is left
        // empty here and is filled by the import of the base.
        return null;
    }

    /**
     * Whether the entity really is a client: that is the only thing that
     * makes a "prior commercial relationship" true.
     */
    private function tieneRelacionPrevia(Entidad $entidad): bool
    {
        if ($entidad->cliente_desde !== null) {
            return true;
        }

        return in_array((string) $entidad->estado, ['Cliente', 'Activo', 'Propia'], true);
    }

    /**
     * Whether the entity is a natural person. The entity carries the truth
     * (its `tipo_persona`); the mailbox is only a hint.
     */
    private function esPersonaNatural(Entidad $entidad): bool
    {
        return (string) $entidad->tipo_persona === 'Natural';
    }

    /**
     * Recomputes the classification of the subscribers that already exist.
     *
     * Only the four classification fields are written. The sequence, the
     * schedule, the counters and the state of every subscriber are left
     * untouched: this is a data fix, not a restart.
     */
    private function reclasificar(FrioCampania $campania, bool $dryRun): int
    {
        $this->info('Reclasificando los suscriptores existentes de '.$campania->codigo.'...');

        // The two doors of the sequence. If the classification changes which
        // door a subscriber goes through, the step is corrected with it: a
        // natural person cannot start at the commercial step, and a company
        // does not need to be asked for a permission it never required.
        $pasoAutorizacion = $campania->pasos()
            ->where('tipo', FrioPaso::TIPO_AUTORIZACION)
            ->orderBy('orden')
            ->first();

        $pasoComercial = $campania->pasos()
            ->where('tipo', FrioPaso::TIPO_COMERCIAL)
            ->orderBy('orden')
            ->first();

        $revisados = 0;
        $cambiados = 0;
        $detalle = [];

        FrioSuscriptor::query()
            ->where('campania_id', $campania->id)
            ->with(['entidad', 'contacto'])
            ->chunkById(200, function ($suscriptores) use ($dryRun, $pasoAutorizacion, $pasoComercial, &$revisados, &$cambiados, &$detalle): void {
                foreach ($suscriptores as $suscriptor) {
                    $entidad = $suscriptor->entidad;
                    $contacto = $suscriptor->contacto;

                    if ($entidad === null || $contacto === null) {
                        continue;
                    }

                    $revisados++;

                    $clasificacion = $this->clasificador->clasificar(
                        (string) $contacto->email_contacto,
                        trim((string) $contacto->nombres.' '.(string) $contacto->apellidos),
                        (string) $entidad->nombre,
                        $entidad->dominio,
                        $this->tieneRelacionPrevia($entidad),
                        $this->esPersonaNatural($entidad),
                    );

                    $cambia = $suscriptor->tipo_destinatario !== $clasificacion['tipo_destinatario']
                        || $suscriptor->base_legal !== $clasificacion['base_legal']
                        || $suscriptor->autorizacion_estado !== $clasificacion['autorizacion_estado'];

                    if (! $cambia) {
                        continue;
                    }

                    $cambiados++;
                    $transicion = $suscriptor->base_legal.' -> '.$clasificacion['base_legal'];
                    $detalle[$transicion] = ($detalle[$transicion] ?? 0) + 1;

                    if ($dryRun) {
                        continue;
                    }

                    $suscriptor->tipo_destinatario = $clasificacion['tipo_destinatario'];
                    $suscriptor->base_legal = $clasificacion['base_legal'];
                    $suscriptor->autorizacion_estado = $clasificacion['autorizacion_estado'];
                    $suscriptor->motivo_clasificacion = $clasificacion['motivo'];

                    // Only a subscriber that has received NOTHING can have
                    // its step corrected: rewinding one that already got an
                    // email would send it twice.
                    if ($suscriptor->envios_total === 0) {
                        $requierePermiso = $clasificacion['autorizacion_estado'] === FrioSuscriptor::AUTORIZACION_PENDIENTE;

                        if ($requierePermiso && $pasoAutorizacion !== null) {
                            $suscriptor->proximo_paso_id = $pasoAutorizacion->id;
                        } elseif (! $requierePermiso && $pasoComercial !== null
                            && $suscriptor->proximo_paso_id === $pasoAutorizacion?->id) {
                            $suscriptor->proximo_paso_id = $pasoComercial->id;
                        }
                    }

                    $suscriptor->save();
                }
            });

        $this->newLine();
        $this->info("Revisados: {$revisados}, reclasificados: {$cambiados}".($dryRun ? ' (dry-run)' : ''));

        foreach ($detalle as $transicion => $cuantos) {
            $this->line("  - {$transicion}: {$cuantos}");
        }

        return self::SUCCESS;
    }
}
