<?php

namespace App\Console\Commands;

use App\Frio\Models\FrioCampania;
use App\Frio\Services\AudienciaFrioService;
use Illuminate\Console\Command;

/**
 * Proyecta la audiencia de una campana en frio a partir de sus criterios.
 *
 *   php artisan frio:audiencia LIDERAZGO
 *   php artisan frio:audiencia LIDERAZGO --preview
 *
 * Con `--preview` solo cuenta: no escribe nada.
 */
class ProyectarAudienciaFrioCommand extends Command
{
    protected $signature = 'frio:audiencia
        {campania : codigo o id de la campana}
        {--preview : solo cuenta, no escribe}
        {--purgar : saca de la campana a quien ya no esta en la audiencia (solo sin envios)}';

    protected $description = 'Proyecta la audiencia de una campana en frio por sus criterios (incluidas las etiquetas)';

    public function handle(AudienciaFrioService $servicio): int
    {
        $referencia = (string) $this->argument('campania');

        $campania = is_numeric($referencia)
            ? FrioCampania::find((int) $referencia)
            : FrioCampania::where('codigo', $referencia)->first();

        if ($campania === null) {
            $this->error("No existe la campana '{$referencia}'.");
            return 1;
        }

        $criterios = $servicio->criterios($campania);
        $this->line('Criterios: ' . json_encode($criterios, JSON_UNESCAPED_UNICODE));

        $audiencia = $servicio->contactos($campania);
        $this->line('Contactos que entran: ' . count($audiencia));

        $porBase = [];
        foreach ($audiencia as $contacto) {
            $porBase[$contacto['base_legal']] = ($porBase[$contacto['base_legal']] ?? 0) + 1;
        }
        foreach ($porBase as $base => $n) {
            $this->line('  base legal ' . $base . ': ' . $n);
        }

        if ($this->option('preview')) {
            $this->line('(preview: no se escribio nada)');
            return 0;
        }

        $resultado = $servicio->proyectar($campania, (bool) $this->option('purgar'));
        $this->info(
            'Suscriptores nuevos: ' . $resultado['nuevos']
            . ' | actualizados: ' . $resultado['existentes']
            . ' | sacados: ' . $resultado['eliminados']
        );

        return 0;
    }
}
