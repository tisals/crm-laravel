<?php

namespace App\Console\Commands;

use App\Application\UseCases\Oportunidad\StoreOportunidadUseCase;
use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\ClasificarDestinatarioService;
use App\Models\Entidad;
use Illuminate\Console\Command;
use Modules\CRM\Models\Contacto;
use Modules\CRM\Models\Oportunidad;
use Modules\CRM\Models\PipelineEtapa;

/**
 * Subscribes the prospects that are ALREADY in the CRM to the cold contact
 * pipeline.
 *
 * They are not new leads: they are the companies that already subscribed to
 * deseguridad (which is part of tecnoinnsoft), so there is a commercial
 * relationship and their contact does not need a new authorization. They
 * were, however, never in a campaign, so they had no sequence, no event log
 * and no metrics.
 */
class ImportFrioExistentesCommand extends Command
{
    protected $signature = 'crm:import-frio-existentes
        {--campana=TIS : The code of the campaign}
        {--linea= : Only the entities of this business line (Deseguridad, Tecnoinnsoft)}
        {--estado=Prospecto : Only the entities in this state (empty = all)}
        {--limit=0 : How many to process (0 = all)}
        {--dry-run : Report what would happen without writing anything}';

    protected $description = 'Suscribe al pipeline de contacto frío los prospectos que ya estan en el CRM';

    public function __construct(
        private readonly ClasificarDestinatarioService $clasificador,
        private readonly StoreOportunidadUseCase $storeOportunidad,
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

        $etapa = PipelineEtapa::where('pipeline_id', $campania->pipeline_id)
            ->orderBy('orden')
            ->first();

        if ($etapa === null) {
            return;
        }

        $this->storeOportunidad->execute([
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'pipeline_id' => $campania->pipeline_id,
            'pipeline_etapa_id' => $etapa->id,
            // `oportunidad.fecha` is NOT NULL.
            'fecha' => now()->toDateString(),
            'estado' => 'Activa',
            'fuente_canal' => 'Frio',
            'linea_negocio' => $campania->marca ?? 'Tecnoinnsoft',
            'observaciones' => 'Suscrito a la campaña de contacto frío '.$campania->codigo.'.',
        ]);
    }

    private function suscribir(Entidad $entidad, Contacto $contacto, FrioCampania $campania): void
    {
        $existente = FrioSuscriptor::where('campania_id', $campania->id)
            ->where('contacto_id', $contacto->id)
            ->first();

        if ($existente !== null) {
            return;
        }

        // There is already a relationship: no new authorization is needed.
        $clasificacion = $this->clasificador->clasificar(
            (string) $contacto->email_contacto,
            trim((string) $contacto->nombres.' '.(string) $contacto->apellidos),
            (string) $entidad->nombre,
            $entidad->dominio,
            true,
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
}
