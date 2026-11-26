<?php

namespace App\Console\Commands;

use App\Frio\Services\VerificarTamanoService;
use App\Models\Entidad;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;

/**
 * Reads the size of the companies from their own public record.
 *
 * The SG-SST applies a different set of standards depending on the size of
 * the company (and on its risk class): a company with up to 50 workers of
 * risk class I-III has 21 standards on its public page. Counting them
 * tells us the band, and it is the only source of the size that exists
 * (there is no national dataset of headcounts).
 *
 * The consultation is public and read-only: one request per company, and
 * the requests go in parallel because the site answers in ~2,5 s.
 */
class VerificarTamanoCommand extends Command
{
    protected $signature = 'crm:frio-verificar-tamano
        {--limit=0 : How many companies to check (0 = all)}
        {--lote=20 : How many requests in parallel}
        {--forzar : Re-check the companies that already have a value}
        {--sin-dato : Only the companies whose size is not known}';

    protected $description = 'Verifica el tamaño de las empresas contando los estándares de su página pública del SG-SST';

    public function __construct(
        private readonly VerificarTamanoService $verificador,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $consulta = Entidad::query()->whereNotNull('sgrst_url')->where('sgrst_url', '<>', '');

        if ($this->option('sin-dato')) {
            $consulta->whereNull('sgrst_estandares');
        } elseif (! $this->option('forzar')) {
            $consulta->whereNull('sgrst_estandares');
        }

        $limite = (int) $this->option('limit');

        if ($limite > 0) {
            $consulta->limit($limite);
        }

        $total = (clone $consulta)->count();

        if ($total === 0) {
            $this->info('No hay empresas con la URL del SG-SST para verificar.');

            return self::SUCCESS;
        }

        $lote = max(1, (int) $this->option('lote'));
        $verificadas = 0;
        $conDato = 0;
        $sinDato = 0;

        $this->info("Verificando el tamaño de {$total} empresas ({$lote} en paralelo)...");

        $barra = $this->output->createProgressBar($total);
        $barra->start();

        $consulta->orderBy('id')->chunk($lote, function ($entidades) use (&$verificadas, &$conDato, &$sinDato, $barra): void {
            $respuestas = Http::pool(function (Pool $pool) use ($entidades) {
                return $entidades->map(function (Entidad $entidad) use ($pool) {
                    return $pool->get((string) $entidad->sgrst_url, [
                        'timeout' => 40,
                        'connectTimeout' => 15,
                        'headers' => [
                            'User-Agent' => 'Mozilla/5.0 (compatible; Tecnoinnsoft CRM)',
                        ],
                    ]);
                })->all();
            });

            foreach ($entidades as $indice => $entidad) {
                $respuesta = $respuestas[$indice] ?? null;

                $conteo = null;

                if ($respuesta !== null && $respuesta->successful()) {
                    $conteo = $this->verificador->contarEstandares($respuesta->body());
                }

                if ($conteo !== null) {
                    $entidad->sgrst_estandares = $conteo;
                    $entidad->save();
                    $conDato++;
                } else {
                    $sinDato++;
                }

                $verificadas++;
                $barra->advance();
            }
        });

        $barra->finish();
        $this->newLine(2);

        $this->info(sprintf(
            'Verificadas: %d (con tamaño: %d, sin dato: %d)',
            $verificadas,
            $conDato,
            $sinDato,
        ));

        return self::SUCCESS;
    }
}
