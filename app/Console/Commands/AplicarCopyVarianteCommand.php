<?php

namespace App\Console\Commands;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioPaso;
use App\Frio\Services\CopiaCampanaTis;
use App\Frio\Services\CopiaCampanaTisVariante;
use Illuminate\Console\Command;

/**
 * Applies the VARIANT copy (the direct-response playbook) to the steps of a
 * campaign, with TWO versions of the subject per step.
 *
 * The copy of a campaign is DATA (it is approved on the review screen), so
 * this command is the way to change it in bulk: the two subjects of each step
 * are the A/B test (A goes to the `critico` band, B to the rest) and the
 * bodies are the playbook ones.
 *
 * Without `--aprobar` the steps go to `borrador` and inactive, which is what
 * the review screen expects ("what is approved is what was read"). With it,
 * they are left ready to send.
 */
class AplicarCopyVarianteCommand extends Command
{
    protected $signature = 'crm:frio-copy-variante
                            {campana : El codigo de la campana (por ejemplo TIS-200)}
                            {--aprobar : Deja los pasos listos para enviar (aprobados y activos)}';

    protected $description = 'Aplica la copy variante (playbook de venta directa) a los pasos de una campana, con dos versiones de asunto por paso';

    public function handle(): int
    {
        $codigo = trim((string) $this->argument('campana'));

        $campania = FrioCampania::where('codigo', $codigo)->first();

        if ($campania === null) {
            $this->error("No existe la campana {$codigo}.");

            return self::FAILURE;
        }

        $aprobado = (bool) $this->option('aprobar');

        $pasos = FrioPaso::where('campania_id', $campania->id)
            ->orderBy('orden')
            ->get()
            ->keyBy('orden');

        foreach (CopiaCampanaTisVariante::pasos() as $datos) {
            $paso = $pasos->get($datos['orden']);

            if ($paso === null) {
                $this->warn("  La campana no tiene el paso {$datos['orden']}: no se crea (la secuencia es de la campana).");

                continue;
            }

            $paso->update($datos + [
                'estado' => $aprobado ? FrioPaso::ESTADO_APROBADO : FrioPaso::ESTADO_BORRADOR,
                'activo' => $aprobado,
                'copy_hash' => CopiaCampanaTis::hashDe($datos),
            ]);

            $this->line(sprintf(
                '  paso %d | A: %s | B: %s | %s',
                $datos['orden'],
                $datos['asunto'],
                (string) ($datos['asunto_b'] ?? '(sin B)'),
                $aprobado ? 'aprobado y activo' : 'en borrador (falta aprobarlo)'
            ));
        }

        if (! $aprobado) {
            $this->newLine();
            $this->warn('Los pasos quedaron en borrador: hay que aprobarlos en la pantalla antes de que salgan.');
        }

        return self::SUCCESS;
    }
}
