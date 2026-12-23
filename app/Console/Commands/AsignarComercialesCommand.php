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
 * IT IS MULTITENANT: a company can be in the portfolio of MORE THAN ONE
 * commercial, one per brand. The 2.030 companies that worked with
 * deseguridad are of both brands, and they stay in BOTH portfolios: the
 * one of tecnoinnsoft and the one of safe-health. The rest are only in
 * the portfolio of tecnoinnsoft.
 *
 * WHERE THE LINE COMES FROM: the migration of the tenant put every
 * entity of deseguridad under tecnoinnsoft, and the line of the entity
 * no longer says which one it was. The line of its OPPORTUNITY still
 * does: the CSV of the ERP kept "Linea Negocio" per opportunity, and
 * that is where "Deseguridad" survived.
 *
 * The companies of the own house ("Propia") are not a commercial's
 * portfolio: they are left alone.
 */
class AsignarComercialesCommand extends Command
{
    protected $signature = 'crm:asignar-comerciales
        {--tecnoinnsoft=innovacionydesarrollo.tis@gmail.com : The commercial of the Tecnoinnsoft line}
        {--deseguridad=direccion.tis@gmail.com : The commercial of the Deseguridad (safe-health) line}
        {--criterio=alguna : alguna, ultima or mayor}
        {--solo= : Devolverle la cartera a UN usuario, SIN tocar la de los demas (se suma, no se reemplaza)}
        {--simular : Report what would change without writing anything}';

    protected $description = 'Asigna las entidades al comercial de su linea de negocio (multitenant: una entidad puede estar en dos carteras)';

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

        // El modo SOLO: se le devuelve la cartera a UN usuario (la de su
        // linea) y NO se toca la de los demas. Es el modo de
        // recuperacion: cuando una cartera se pierde (un reset de la
        // base), se le devuelve a esa persona SIN moverle el trabajo a
        // los otros.
        $solo = trim((string) $this->option('solo'));
        $soloUsuario = $solo === '' ? null : $this->usuario($solo);

        if ($solo !== '' && $soloUsuario === null) {
            return self::FAILURE;
        }

        $this->info("Asignando por linea de negocio (criterio: {$criterio})...");

        $enTecnologia = 0;
        $enDeseguridad = 0;
        $enLasDos = 0;
        $cambios = 0;

        foreach ($this->entidades() as $entidad) {
            $linea = $this->lineaDe($entidad, $criterio);

            // Multitenant: the company of tecnoinnsoft is in that
            // portfolio, and the one that also worked with deseguridad is
            // in the two.
            $comerciales = [$tecnoinnsoft->id];

            if ($linea === 'Deseguridad') {
                $comerciales[] = $deseguridad->id;
                $enDeseguridad++;
                $enLasDos++;
            } else {
                $enTecnologia++;
            }

            $actual = DB::table('entidad_usuario')
                ->where('entidad_id', $entidad->id)
                ->pluck('usuario_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            // El modo SOLO: se le SUMA la empresa al usuario pedido y la
            // cartera de los demas no se toca (ni se borra nada).
            if ($soloUsuario !== null) {
                if (! in_array($soloUsuario->id, $comerciales, true)) {
                    continue;
                }

                if (in_array($soloUsuario->id, $actual, true)) {
                    continue;
                }

                $cambios++;

                if ($simular) {
                    continue;
                }

                DB::table('entidad_usuario')->insert([
                    'entidad_id' => $entidad->id,
                    'usuario_id' => $soloUsuario->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                continue;
            }

            sort($actual);
            $queridas = $comerciales;
            sort($queridas);

            if ($actual === $queridas) {
                continue;
            }

            $cambios++;

            if ($simular) {
                continue;
            }

            // The portfolio of a company is EXACTLY the one of its
            // brands: the round-robin of the seeder did not mean anything.
            DB::table('entidad_usuario')->where('entidad_id', $entidad->id)->delete();

            $filas = [];

            foreach ($comerciales as $usuarioId) {
                $filas[] = [
                    'entidad_id' => $entidad->id,
                    'usuario_id' => $usuarioId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            DB::table('entidad_usuario')->insert($filas);
        }

        $this->newLine();
        $this->info('  Solo Tecnoinnsoft: '.$enTecnologia.' -> '.$tecnoinnsoft->email);
        $this->info('  En las dos marcas: '.$enLasDos.' -> '.$tecnoinnsoft->email.' y '.$deseguridad->email);
        $this->info('  Total de la linea Deseguridad: '.$enDeseguridad);
        $this->info('  Asignaciones que cambian: '.$cambios.($simular ? ' (simulacion)' : ''));

        if ($soloUsuario !== null) {
            $this->info('  Cartera devuelta SOLO a '.$soloUsuario->email.' (la de los demas no se toco).');
        }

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
