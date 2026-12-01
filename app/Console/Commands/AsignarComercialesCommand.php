<?php

namespace App\Console\Commands;

use App\Models\Entidad;
use App\Models\Usuario;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Assigns the companies to the commercial of their business line.
 *
 * The assignment used to be a round-robin over three commercials (the
 * seeder counted an index and handed the next company to the next one):
 * it was arithmetic, not a decision. This command replaces it with the
 * line of business, which is what the companies actually belong to.
 *
 * WHERE THE LINE COMES FROM: the migration of the tenant put every
 * entity of deseguridad under tecnoinnsoft, and the line of the entity
 * no longer says which one it was. The line of its OPPORTUNITY still
 * does: the CSV of the ERP kept "Linea Negocio" per opportunity, and
 * that is where "Deseguridad" survived.
 *
 * Three criteria are possible, because an entity can have worked with
 * both lines (1.922 of them do):
 *
 *   --criterio=alguna   the company goes to deseguridad if it EVER had
 *                       an opportunity of that line (2.030 companies).
 *   --criterio=ultima   it goes to the line of its LAST opportunity
 *                       (109 companies: the ones that still work with
 *                       deseguridad today).
 *   --criterio=mayor    it goes to the line it worked with MOST
 *                       (327 companies).
 */
class AsignarComercialesCommand extends Command
{
    protected $signature = 'crm:asignar-comerciales
        {--tecnoinnsoft=innovacionydesarrollo.tis@gmail.com : The commercial of the Tecnoinnsoft line}
        {--deseguridad=direccion.tis@gmail.com : The commercial of the Deseguridad line}
        {--criterio=alguna : alguna, ultima or mayor}
        {--simular : Report what would change without writing anything}';

    protected $description = 'Asigna las entidades al comercial de su linea de negocio';

    public function handle(): int
    {
        $criterio = strtolower(trim((string) $this->option('criterio')));

        if (! in_array($criterio, ['alguna', 'ultima', 'mayor'], true)) {
            $this->error("El criterio \"{$criterio}\" no existe: use alguna, ultima o mayor.");

            return self::FAILURE;
        }

        $tecnoinnsoft = $this->usuario((string) $this->option('tecnoinnsoft'));
        $deseguridad = $this->usuario((string) $this->option('deseguridad'));

        if ($tecnoinnsoft === null || $deseguridad === null) {
            return self::FAILURE;
        }

        if ($tecnoinnsoft->id === $deseguridad->id) {
            $this->error('Las dos lineas no pueden tener el mismo comercial.');

            return self::FAILURE;
        }

        $simular = (bool) $this->option('simular');

        $this->info("Asignando por linea de negocio (criterio: {$criterio})...");

        $asignadas = ['Tecnoinnsoft' => 0, 'Deseguridad' => 0, 'sin_linea' => 0];
        $cambios = 0;

        foreach ($this->entidades() as $entidad) {
            $linea = $this->lineaDe($entidad, $criterio);

            if ($linea === null) {
                $asignadas['sin_linea']++;
                $comercial = $tecnoinnsoft;
            } else {
                $asignadas[$linea]++;
                $comercial = $linea === 'Deseguridad' ? $deseguridad : $tecnoinnsoft;
            }

            $actual = DB::table('entidad_usuario')
                ->where('entidad_id', $entidad->id)
                ->pluck('usuario_id')
                ->all();

            $yaEsta = in_array($comercial->id, $actual, true);

            if ($yaEsta && count($actual) === 1) {
                continue;
            }

            $cambios++;

            if ($simular) {
                continue;
            }

            // The company belongs to ONE commercial: the old assignment is
            // replaced, not added to.
            DB::table('entidad_usuario')->where('entidad_id', $entidad->id)->delete();

            DB::table('entidad_usuario')->insert([
                'entidad_id' => $entidad->id,
                'usuario_id' => $comercial->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->newLine();
        $this->info('  Tecnoinnsoft: '.$asignadas['Tecnoinnsoft'].' -> '.$tecnoinnsoft->email);
        $this->info('  Deseguridad: '.$asignadas['Deseguridad'].' -> '.$deseguridad->email);
        $this->info('  Sin linea (van a Tecnoinnsoft): '.$asignadas['sin_linea']);
        $this->info('  Asignaciones que cambian: '.$cambios.($simular ? ' (simulacion)' : ''));

        return self::SUCCESS;
    }

    /**
     * The commercial of a line, by its email.
     */
    private function usuario(string $email): ?Usuario
    {
        $usuario = Usuario::where('email', trim($email))->first();

        if ($usuario === null) {
            $this->error("No existe el usuario \"{$email}\".");

            return null;
        }

        return $usuario;
    }

    /**
     * The companies that can be assigned: every one but the ones of the
     * own house (they are not a commercial's portfolio).
     *
     * @return \Illuminate\Support\Collection<int, Entidad>
     */
    private function entidades()
    {
        return Entidad::whereNull('deleted_at')
            ->where('estado', '<>', 'Propia')
            ->orderBy('id')
            ->get();
    }

    /**
     * The line of a company, by its opportunities.
     */
    private function lineaDe(Entidad $entidad, string $criterio): ?string
    {
        $oportunidades = DB::table('oportunidad')
            ->where('entidad_id', $entidad->id)
            ->whereIn('linea_negocio', ['Tecnoinnsoft', 'Deseguridad'])
            ->get(['linea_negocio', 'fecha']);

        if ($oportunidades->isEmpty()) {
            return null;
        }

        if ($criterio === 'alguna') {
            return $oportunidades->contains('linea_negocio', 'Deseguridad') ? 'Deseguridad' : 'Tecnoinnsoft';
        }

        if ($criterio === 'ultima') {
            $ultima = $oportunidades->sortByDesc('fecha')->first();

            return (string) $ultima->linea_negocio;
        }

        // 'mayor': the line it worked with the most.
        $conteo = $oportunidades->groupBy('linea_negocio')->map->count();

        if ($conteo->isEmpty()) {
            return null;
        }

        $mayor = $conteo->sortDesc()->first();
        $empate = $conteo->filter(fn (int $n) => $n === $mayor)->keys();
        $nombre = $empate->contains('Deseguridad') && $empate->count() > 1
            ? $this->lineaDeMasReciente($oportunidades, $empate->all())
            : $empate->first();

        return (string) $nombre;
    }

    /**
     * When two lines are tied, the one of the LAST opportunity wins.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $oportunidades
     * @param  array<int, string>  $lineas
     */
    private function lineaDeMasReciente($oportunidades, array $lineas): string
    {
        $ultima = $oportunidades->sortByDesc('fecha')->first();

        return in_array((string) $ultima->linea_negocio, $lineas, true)
            ? (string) $ultima->linea_negocio
            : $lineas[0];
    }
}
