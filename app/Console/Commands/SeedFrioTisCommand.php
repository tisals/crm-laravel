<?php

namespace App\Console\Commands;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioPaso;
use App\Frio\Services\CopiaCampanaTis;
use Illuminate\Console\Command;
use Modules\CRM\Models\Pipeline;
use Modules\CRM\Models\PipelineEtapa;

/**
 * Creates the tecnoinnsoft.com campaign: its pipeline, its stages, the
 * campaign itself and the copy of its sequence.
 *
 * The copy lands as DRAFTS: nothing goes out until the copy is read and
 * approved from the review screen. That is the whole point of the review
 * screen: the strategy is written by a human before it touches a single
 * company.
 *
 * The command is idempotent: it can be run again to refresh the drafts
 * without touching what was already approved.
 */
class SeedFrioTisCommand extends Command
{
    protected $signature = 'crm:frio-seed-tis
        {--forzar : Overwrite the steps that were already approved}
        {--pipeline=FRIO_TIS : The code of the pipeline}
        {--campana=TIS : The code of the campaign}';

    protected $description = 'Crea el pipeline, la campaña y la copia de la campaña de contacto frío de tecnoinnsoft.com';

    public function handle(): int
    {
        $codigoPipeline = (string) $this->option('pipeline');
        $codigoCampania = (string) $this->option('campana');

        $pipeline = $this->crearPipeline($codigoPipeline);
        $this->crearEtapas($pipeline);

        $campania = $this->crearCampania($codigoCampania, $pipeline);
        $this->crearPasos($campania, (bool) $this->option('forzar'));

        $this->newLine();
        $this->info('Campaña lista: '.$campania->nombre.' ('.$campania->codigo.')');
        $this->line('  Pipeline: '.$pipeline->nombre.' ('.$pipeline->codigo.')');
        $this->line('  Pasos: '.$campania->pasos()->count().' (estado: '.FrioPaso::ESTADO_BORRADOR.' hasta que se aprueben).');
        $this->line('  La cuenta SMTP se agrega desde la pantalla de cuentas (clave cifrada, nunca en el .env).');

        return self::SUCCESS;
    }

    private function crearPipeline(string $codigo): Pipeline
    {
        $pipeline = Pipeline::where('codigo', $codigo)->first();

        if ($pipeline === null) {
            $pipeline = Pipeline::create([
                'nombre' => 'Contacto frío TIS',
                'codigo' => $codigo,
                'habilitado' => true,
            ]);

            $this->info("Pipeline creado: {$pipeline->nombre} ({$pipeline->codigo}).");
        }

        return $pipeline;
    }

    private function crearEtapas(Pipeline $pipeline): void
    {
        foreach (CopiaCampanaTis::etapas() as $indice => $nombre) {
            $existente = PipelineEtapa::where('pipeline_id', $pipeline->id)
                ->where('nombre', $nombre)
                ->first();

            if ($existente !== null) {
                continue;
            }

            PipelineEtapa::create([
                'pipeline_id' => $pipeline->id,
                'nombre' => $nombre,
                'orden' => $indice + 1,
            ]);
        }
    }

    private function crearCampania(string $codigo, Pipeline $pipeline): FrioCampania
    {
        $campania = FrioCampania::where('codigo', $codigo)->first();

        $datos = [
            'nombre' => 'TIS - Diagnostico digital SG-SST',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'pipeline_id' => $pipeline->id,
            'objetivo' => 'Que la empresa se registre al diagnostico digital, donde queda el consentimiento. Los mensajes son SOLO informativos: nada de venta. El motivo: mejorar sus estandares minimos (SG-SST). Desde el registro, la secuencia de WordPress toma el relevo (test -> plan -> Discovery -> Consultoria).',
            'tope_diario' => 900,
            'requiere_autorizacion' => true,
            'diagnostico_url' => 'https://tecnoinnsoft.com/test-madurez-digital/',
            'criterios' => [
                // The audience of the pilot: companies of up to 100 workers
                // that do not have a technology area.
                //
                // The size is read from the company's own public record
                // crossed with its risk class: the SG-SST applies a
                // different set of standards depending on both (10 = up to
                // 10 workers of risk I-III, 21 = from 11 to 50 of risk
                // I-III, 60 = more than 50 of risk I-III OR any size of
                // risk IV-V). Both verifiable bands are inside "up to 100
                // workers"; the ones that cannot be told are counted, not
                // dropped.
                'tamano_bandas_admitidas' => ['hasta_10', 'hasta_50'],
                'area_tic' => ['no', 'desconocido'],
                'excluir_personas_naturales' => true,
                // The messages are informative only: there is no sale in the
                // cold sequence, the consent comes from the registration.
                'solo_informativo' => true,
            ],
        ];

        if ($campania === null) {
            $campania = FrioCampania::create($datos + ['codigo' => $codigo, 'activa' => false]);

            $this->info("Campaña creada: {$campania->nombre} ({$campania->codigo}).");

            return $campania;
        }

        $campania->update($datos);

        return $campania;
    }

    private function crearPasos(FrioCampania $campania, bool $forzar): void
    {
        $editados = 0;

        foreach (CopiaCampanaTis::pasos() as $datos) {
            // The fingerprint of the copy of the FILE: it is what the seed
            // writes and what the seed compares against.
            $hash = hash('sha256', $this->contenidoDe($datos));

            $existente = FrioPaso::where('campania_id', $campania->id)
                ->where('orden', $datos['orden'])
                ->first();

            if ($existente !== null) {
                if (! $forzar && $existente->estado === FrioPaso::ESTADO_APROBADO) {
                    continue;
                }

                // The copy in the database was edited by hand from the
                // review screen: the fingerprint of the seed that wrote it
                // is not the one of the file, so the file does NOT get to
                // overwrite it. The seed says so and leaves it alone.
                //
                // A row with NO fingerprint (written before the column
                // existed) counts as edited by hand too: the safe way to
                // read an unknown history is to not overwrite it.
                if (! $forzar && $existente->copy_hash !== $hash) {
                    $editados++;

                    $this->warn("  El paso {$datos['orden']} fue editado a mano: no se toca. Use --forzar para reemplazarlo.");

                    continue;
                }

                $existente->update($datos + [
                    'estado' => FrioPaso::ESTADO_BORRADOR,
                    'activo' => false,
                    'copy_hash' => $hash,
                ]);
                $existente->save();

                continue;
            }

            FrioPaso::create($datos + [
                'campania_id' => $campania->id,
                'estado' => FrioPaso::ESTADO_BORRADOR,
                'activo' => false,
                'copy_hash' => $hash,
            ]);
        }

        if ($editados > 0) {
            $this->newLine();
            $this->warn("{$editados} paso(s) editados a mano quedaron como estaban. La copia editada manda hasta que se apruebe y se vuelva a sembrar con --forzar.");
        }
    }

    /**
     * The copy of a step, as the seed writes it.
     */
    private function contenidoDe(array $datos): string
    {
        return implode("\n", [
            (string) ($datos['asunto'] ?? ''),
            (string) ($datos['asunto_b'] ?? ''),
            (string) ($datos['asunto_c'] ?? ''),
            (string) ($datos['preheader'] ?? ''),
            (string) ($datos['cuerpo'] ?? ''),
            (string) ($datos['cta_etiqueta'] ?? ''),
            (string) ($datos['cta_url'] ?? ''),
        ]);
    }
}
