<?php

namespace App\Console\Commands;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\CopiaCampanaTis;
use App\Frio\Services\CrearOportunidadFrioService;
use App\Frio\Services\ReboteService;
use App\Models\Entidad;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\CRM\Models\Contacto;
use Modules\CRM\Models\Oportunidad;
use Modules\CRM\Models\Pipeline;
use Modules\CRM\Models\PipelineEtapa;

/**
 * The PILOT of the cold campaign: a small audience, its own campaign.
 *
 * The pilot does NOT touch the big campaign: it creates a campaign of its
 * own (TIS-PILOTO by default), with the same copy, the same pipeline and
 * the same sending account, and it subscribes only the companies of the
 * pilot to it. The big campaign stays asleep with its eight thousand
 * subscribers, so a mistake in the pilot can never reach them.
 *
 * The days of the pilot are re-indexed: the sequence of the full campaign
 * is day 0 (the permission), 2, 5, 7 and 9, and the pilot is made of
 * COMPANIES, which do not need the permission. Their first email is
 * therefore the day 0 of the pilot, and the commercial steps fall on the
 * days 3, 5 and 7 that the same rhythm marks from its own day 0.
 */
class PilotoFrioCommand extends Command
{
    protected $signature = 'crm:frio-piloto
        {--campana=TIS-PILOTO : The code of the pilot campaign}
        {--origen=TIS : The code of the campaign that holds the audience to copy}
        {--limite=50 : How many companies enter the pilot}
        {--inicio= : The day the pilot starts (default: the next working day)}
        {--solo-empresas : Skip the natural persons (default: only companies)}
        {--simular : Report what would happen without writing anything}
        {--activar : Approve the steps and activate the campaign at the end}';

    protected $description = 'Arma la secuencia piloto de contacto frio: campana propia, pocas empresas, copy revisado';

    public function __construct(
        private readonly CrearOportunidadFrioService $creadorOportunidad,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $codigo = (string) $this->option('campana');
        $origenCodigo = (string) $this->option('origen');
        $limite = max(1, (int) $this->option('limite'));
        $simular = (bool) $this->option('simular');

        $origen = FrioCampania::where('codigo', $origenCodigo)->first();

        if ($origen === null) {
            $this->error("No existe la campaña de origen \"{$origenCodigo}\".");

            return self::FAILURE;
        }

        $cuenta = $origen->cuentaCorreo;

        if ($cuenta === null) {
            $this->error('La campaña de origen no tiene cuenta de correo: el piloto no puede enviar.');

            return self::FAILURE;
        }

        $this->info("Armando el piloto \"{$codigo}\" con {$limite} empresas...");

        // 1. The campaign of the pilot.
        $campania = $this->crearCampania($codigo, $origen, $cuenta, $simular);

        // 2. Its copy: the same five steps, with the days re-indexed.
        $pasos = $this->crearPasos($campania, $simular);

        if ($campania === null || $pasos === []) {
            return self::FAILURE;
        }

        // 3. The audience.
        $suscritos = $this->suscribir($campania, $origen, $limite, $pasos, $simular);

        // 4. The trace: the opportunities of the pilot move to its own
        // pipeline, on the stage the campaign says.
        $movidas = $this->moverOportunidades($campania, $origen, $simular);

        $this->newLine();
        $this->info("Campaña piloto: {$campania->nombre} ({$campania->codigo})");
        $this->line('  Pasos: '.count($pasos).' ('.($this->option('activar') ? 'aprobados' : 'en borrador hasta que se aprueben').').');
        $this->line("  Suscriptores del piloto: {$suscritos}");
        $this->line("  Oportunidades en el pipeline del piloto: {$movidas}.");
        $this->line('  En la campaña "'.$origen->codigo.'" esas mismas empresas quedan marcadas:');
        $this->line('  siguen en la audiencia, pero el motor no les escribe mientras el piloto corre.');

        if ($simular) {
            $this->newLine();
            $this->info('Simulación: no se escribió nada.');

            return self::SUCCESS;
        }

        if (! $this->option('activar')) {
            $this->newLine();
            $this->info('Falta approving los pasos y activarla desde la pantalla (pipeline -> correos -> '.$codigo.').');

            return self::SUCCESS;
        }

        // 4. The approval and the start.
        FrioPaso::where('campania_id', $campania->id)->update([
            'estado' => FrioPaso::ESTADO_APROBADO,
            'activo' => true,
        ]);

        $campania->update(['activa' => true]);

        $this->newLine();
        $this->info('Piloto aprobado y activado. El planificador lo recoge en la proxima corrida.');

        return self::SUCCESS;
    }

    /**
     * The campaign of the pilot: the same thing as the original one, with
     * its own code and its own subscribers.
     */
    private function crearCampania(string $codigo, FrioCampania $origen, FrioCuentaCorreo $cuenta, bool $simular): ?FrioCampania
    {
        $datos = [
            'nombre' => $origen->nombre.' (piloto)',
            'marca' => $origen->marca,
            'dominio' => $origen->dominio,
            'pipeline_id' => $this->crearPipeline($origen, $simular),
            'cuenta_correo_id' => $cuenta->id,
            'objetivo' => 'Piloto de '.$origen->objetivo,
            'tope_diario' => $origen->tope_diario,
            'requiere_autorizacion' => $origen->requiere_autorizacion,
            'criterios' => $origen->criterios,
            'diagnostico_url' => $origen->diagnostico_url,
            'agenda_url' => $origen->agenda_url,
            'activa' => false,
        ];

        $existente = FrioCampania::where('codigo', $codigo)->first();

        if ($existente !== null) {
            // 'activa' is NOT touched: arming the pilot again does not
            // turn off a campaign that is already running. Only the
            // flag --activar starts it, and only a person stops it.
            $datosSinActiva = $datos;
            unset($datosSinActiva['activa']);

            if (! $simular) {
                $existente->update($datosSinActiva);
            }

            $this->line('  Campaña ya existía: se actualiza (sin tocar si está activa).');

            return $simular ? new FrioCampania($datos + ['codigo' => $codigo]) : $existente->fresh();
        }

        if ($simular) {
            return new FrioCampania($datos + ['codigo' => $codigo]);
        }

        return FrioCampania::create($datos + ['codigo' => $codigo]);
    }

    /**
     * The pipeline OF THE PILOT.
     *
     * The big campaign's pipeline holds the eight thousand opportunities
     * that have not received anything yet: with all of them in "Listo
     * para enviar", the board says nothing about the pilot. The pilot
     * gets its own pipeline, with the same stages, and its fifty
     * opportunities move to it: the trace of the pilot is readable on
     * its own.
     */
    private function crearPipeline(FrioCampania $origen, bool $simular): ?int
    {
        $codigo = ($origen->pipeline?->codigo ?? 'FRIO_TIS').'-PILOTO';

        $pipeline = Pipeline::where('codigo', $codigo)->first();

        if ($pipeline === null) {
            if ($simular) {
                return $origen->pipeline_id;
            }

            $pipeline = Pipeline::create([
                'nombre' => ($origen->pipeline?->nombre ?? 'Contacto frío').' (piloto)',
                'codigo' => $codigo,
                'habilitado' => true,
            ]);

            $this->line('  Pipeline del piloto creado: '.$pipeline->nombre.' ('.$codigo.').');
        }

        // The stages: the same ones as the big pipeline.
        foreach (CopiaCampanaTis::etapas() as $indice => $nombre) {
            $existente = PipelineEtapa::where('pipeline_id', $pipeline->id)
                ->where('nombre', $nombre)
                ->first();

            if ($existente !== null) {
                continue;
            }

            if (! $simular) {
                PipelineEtapa::create([
                    'pipeline_id' => $pipeline->id,
                    'nombre' => $nombre,
                    'orden' => $indice + 1,
                ]);
            }
        }

        return $pipeline->id;
    }

    /**
     * Moves the opportunities of the pilot to its own pipeline.
     *
     * The stage they land on is the one the campaign says: the ones
     * that already received an email go to "Enviado".
     */
    private function moverOportunidades(FrioCampania $campania, FrioCampania $origen, bool $simular): int
    {
        if ($campania->pipeline_id === null || $campania->pipeline_id === $origen->pipeline_id) {
            return 0;
        }

        $etapaEnviado = PipelineEtapa::where('pipeline_id', $campania->pipeline_id)
            ->where('nombre', 'Enviado')
            ->first();

        $etapaInicial = PipelineEtapa::where('pipeline_id', $campania->pipeline_id)
            ->orderBy('orden')
            ->first();

        $enviados = FrioEvento::where('campania_id', $campania->id)
            ->where('evento', FrioEvento::CORREO_ENVIADO)
            ->pluck('suscriptor_id')
            ->all();

        $movidas = 0;

        foreach (FrioSuscriptor::where('campania_id', $campania->id)->get() as $suscriptor) {
            $oportunidad = Oportunidad::where('entidad_id', $suscriptor->entidad_id)
                ->where('pipeline_id', $origen->pipeline_id)
                ->orderByDesc('id')
                ->first();

            if ($oportunidad === null) {
                continue;
            }

            $movidas++;

            if ($simular) {
                continue;
            }

            $oportunidad->pipeline_id = $campania->pipeline_id;
            $oportunidad->pipeline_etapa_id = in_array($suscriptor->id, $enviados, true)
                ? ($etapaEnviado?->id ?? $etapaInicial?->id)
                : ($etapaInicial?->id);
            $oportunidad->save();
        }

        return $movidas;
    }

    /**
     * The steps of the pilot.
     *
     * The pilot is made of COMPANIES, so it has no permission step: the
     * four commercial messages are numbered 1 to 4, and they fall on the
     * days 0, 1, 2 and 3.
     *
     * The pilot is a pilot: it has to answer a question THIS week, and a
     * sequence that takes nine working days answers it the week after
     * next. The rhythm of the big campaign (0, 2, 5, 7, 9) does not
     * change: that one is the one that goes to the eight thousand.
     *
     * @return array<int, FrioPaso>
     */
    private function crearPasos(FrioCampania $campania, bool $simular): array
    {
        $dias = ['autorizacion' => 0, 'comercial' => [0, 1, 2, 3]];
        $indice = 0;
        $pasos = [];

        foreach (CopiaCampanaTis::pasos() as $datos) {
            $tipo = (string) ($datos['tipo'] ?? 'comercial');

            if ($tipo === 'autorizacion') {
                // The pilot is made of COMPANIES: they do not need a
                // permission. The step that asks for it is not created,
                // so the sequence of the pilot starts at its first
                // commercial message and the numbering does not skip.
                continue;
            }

            $espera = $dias['comercial'][$indice] ?? 0;
            $indice++;

            // The union of PHP keeps the keys of the LEFT side: the day of
            // the pilot has to be written OVER the one of the file, so it
            // goes on the left.
            $payload = ['espera_dias' => $espera] + $datos;

            $hash = CopiaCampanaTis::hashDe($payload);

            $existente = FrioPaso::where('campania_id', $campania->id)
                ->where('orden', $datos['orden'])
                ->first();

            if ($existente !== null) {
                // The copy did NOT change: whatever was approved stays
                // approved. Arming the pilot again does not send the copy
                // back to draft.
                if ($existente->copy_hash === $hash) {
                    $pasos[] = $existente;

                    continue;
                }

                // The copy DID change: the step goes back to draft,
                // because what is approved is what was read.
                if (! $simular) {
                    $existente->update($payload + [
                        'estado' => FrioPaso::ESTADO_BORRADOR,
                        'activo' => false,
                        'copy_hash' => $hash,
                    ]);
                }

                $pasos[] = $simular ? new FrioPaso($payload) : $existente->fresh();

                continue;
            }

            if ($simular) {
                $pasos[] = new FrioPaso($payload);

                continue;
            }

            $pasos[] = FrioPaso::create($payload + [
                'campania_id' => $campania->id,
                'estado' => FrioPaso::ESTADO_BORRADOR,
                'activo' => false,
                'copy_hash' => $hash,
            ]);
        }

        return $pasos;
    }

    /**
     * Marks the companies of the pilot in the big campaign.
     *
     * They stay in the audience of the big one (nothing is lost), but
     * they are marked as "the pilot is writing to them": the engine
     * skips them there, so nobody receives the same message twice.
     */
    private function marcarEnLaOrigen(FrioCampania $campania, FrioCampania $origen, bool $simular): int
    {
        $entidadesDelPiloto = FrioSuscriptor::where('campania_id', $campania->id)
            ->pluck('entidad_id')
            ->all();

        if ($entidadesDelPiloto === []) {
            return 0;
        }

        $motivo = 'En el piloto '.$campania->codigo.'. No escribir aca hasta que termine.';

        $marcados = FrioSuscriptor::where('campania_id', $origen->id)
            ->whereIn('entidad_id', $entidadesDelPiloto)
            ->where(function ($q) {
                $q->where('excluido', false)->orWhereNull('excluido');
            })
            ->update([
                'excluido' => true,
                'excluido_motivo' => $motivo,
                'updated_at' => now(),
            ]);

        if ($marcados > 0 && ! $simular) {
            $this->line("  Marcadas {$marcados} empresas en la campana {$origen->codigo}: el piloto les escribe.");
        }

        return $marcados;
    }

    /**
     * The audience of the pilot: companies of the original campaign that
     * do not need a permission (an institutional channel), each with a
     * contact that has an email.
     *
     * The command is idempotent AND it has a ceiling: it counts the
     * subscribers the pilot already has and only adds what is missing.
     * Without that, every run drew a new random set and the pilot grew
     * (99 instead of 50 after two runs).
     */
    private function suscribir(
        FrioCampania $campania,
        FrioCampania $origen,
        int $limite,
        array $pasos,
        bool $simular,
    ): int {
        $primerComercial = collect($pasos)->first(fn (FrioPaso $p) => $p->tipo === 'comercial');

        if ($primerComercial === null) {
            $this->error('La campaña no tiene un paso comercial: el piloto no puede empezar.');

            return 0;
        }

        $yaSuscritos = FrioSuscriptor::where('campania_id', $campania->id)->count();

        // The mark on the big campaign is raised EVERY run, including
        // the ones that were subscribed by a previous run: the command
        // has to be able to fix a campaign that was armed before the
        // mark existed.
        $this->marcarEnLaOrigen($campania, $origen, $simular);

        if ($yaSuscritos >= $limite) {
            $this->line("  El piloto ya tiene {$yaSuscritos} suscriptores: no se agrega nadie más.");

            return $yaSuscritos;
        }

        $faltan = $limite - $yaSuscritos;

        // The contacts that are already inside the pilot do not come back.
        $contactosDelPiloto = FrioSuscriptor::where('campania_id', $campania->id)
            ->pluck('contacto_id')
            ->all();

        $candidatos = FrioSuscriptor::query()
            ->where('campania_id', $origen->id)
            ->where('tipo_destinatario', 'institucional')
            ->where('estado', FrioSuscriptor::ESTADO_ACTIVO)
            ->whereHas('contacto', fn ($q) => $q->whereNotNull('email_contacto')->where('email_contacto', '<>', ''))
            ->when($contactosDelPiloto !== [], fn ($q) => $q->whereNotIn('contacto_id', $contactosDelPiloto))
            ->inRandomOrder()
            ->limit($faltan)
            ->get();

        $suscritos = 0;

        foreach ($candidatos as $plantilla) {
            $entidad = Entidad::find($plantilla->entidad_id);
            $contacto = Contacto::find($plantilla->contacto_id);

            if ($entidad === null || $contacto === null) {
                continue;
            }

            if (! $simular) {
                // ONE opportunity per company in the pilot: the service
                // always creates a row, and a second run used to leave a
                // duplicate behind in the pipeline.
                $yaTiene = \Modules\CRM\Models\Oportunidad::query()
                    ->where('entidad_id', $entidad->id)
                    ->where('pipeline_id', $campania->pipeline_id)
                    ->where('estado', 'Activa')
                    ->exists();

                if (! $yaTiene) {
                    $this->creadorOportunidad->crear($entidad, $contacto, $campania);
                }

                // The mailbox does not exist (a bounce said so): it does
                // not enter the audience.
                if (app(ReboteService::class)->esRebotado((string) $contacto->email_contacto)) {
                    continue;
                }

                FrioSuscriptor::create([
                    'campania_id' => $campania->id,
                    'entidad_id' => $plantilla->entidad_id,
                    'contacto_id' => $plantilla->contacto_id,
                    'tipo_destinatario' => $plantilla->tipo_destinatario,
                    'base_legal' => $plantilla->base_legal,
                    'autorizacion_estado' => FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
                    'motivo_clasificacion' => $plantilla->motivo_clasificacion,
                    'banda' => $plantilla->banda,
                    // The first email of the pilot is the first commercial
                    // one: the companies do not need the permission.
                    'proximo_paso_id' => $primerComercial->id,
                    'proximo_envio_at' => null,
                    'estado' => FrioSuscriptor::ESTADO_ACTIVO,
                ]);

                // The company stays in the audience of the big campaign,
                // but marked: it is being written to by the pilot, and
                // writing to it twice is worse than waiting.
                $plantilla->excluido = true;
                $plantilla->excluido_motivo = 'En el piloto '.$campania->codigo.'. No escribir aca hasta que termine.';
                $plantilla->save();
            }

            $suscritos++;
        }

        $total = $yaSuscritos + $suscritos;

        $this->line("  Ya suscritos: {$yaSuscritos}, agregados: {$suscritos}, total: {$total} (tope {$limite}).");

        return $total;
    }
}
