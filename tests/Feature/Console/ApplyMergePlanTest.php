<?php

namespace Tests\Feature\Console;

use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * crm:apply-merge-plan — la unificación de duplicados de golpe.
 *
 * El plan es un CSV (el que arma `crm:plan-merge-duplicados`). Este
 * comando lo aplica: mueve TODO a la ganadora y entierra la huérfana de
 * forma suave.
 *
 * Lo que hay que garantizar:
 *   - el dry-run no toca nada;
 *   - las filas "A REVISAR" (seguro=0) NO se aplican sin pedirlo;
 *   - el ORDEN importa: si una entidad es huérfana en una fila y ganadora
 *     en otra, la fila donde es ganadora va primero (si no, sus datos se
 *     irían a una entidad que después se borra).
 */
class ApplyMergePlanTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The header of the real plan.
     */
    private const ENCABEZADO = 'motivo,clave,seguro,id_ganadora,nombre_ganadora,id_huerfana,nombre_huerfana,datos_ganadora,datos_huerfana,contactos,oportunidades,seguimientos,apps,usuarios,suscriptores';

    #[Test]
    public function el_dry_run_no_toca_nada(): void
    {
        $ganadora = $this->entidad('ACME S.A.S.', '900123456-7');
        $huerfana = $this->entidad('ACME SA', '900123456-7');

        $oportunidad = $this->oportunidad($huerfana->id);

        $csv = $this->plan([
            $this->fila($ganadora->id, 'ACME S.A.S.', $huerfana->id, 'ACME SA', 1),
        ]);

        $this->artisan('crm:apply-merge-plan', ['--file' => $csv, '--dry-run' => true])
            ->assertSuccessful();

        // Nada se movio: la oportunidad sigue en la huerfana y la huerfana
        // esta viva.
        $this->assertSame(
            $huerfana->id,
            (int) DB::table('oportunidad')->where('id', $oportunidad)->value('entidad_id'),
            'El dry-run no puede mover nada.'
        );
        $this->assertNull(Entidad::withTrashed()->find($huerfana->id)?->deleted_at);

        @unlink($csv);
    }

    #[Test]
    public function aplica_solo_las_filas_seguras(): void
    {
        $ganadora = $this->entidad('ACME S.A.S.', '900123456-7');
        $huerfana = $this->entidad('ACME SA', '900123456-7');

        $otraGanadora = $this->entidad('BALON S.A.S.', '900222222-2');
        $otraHuerfana = $this->entidad('BALON SA', '900222222-2');

        $oportunidadSegura = $this->oportunidad($huerfana->id);
        $oportunidadInsegura = $this->oportunidad($otraHuerfana->id);

        $csv = $this->plan([
            $this->fila($ganadora->id, 'ACME S.A.S.', $huerfana->id, 'ACME SA', 1),
            // La que esta "A REVISAR": no se aplica.
            $this->fila($otraGanadora->id, 'BALON S.A.S.', $otraHuerfana->id, 'BALON SA', 0),
        ]);

        $this->artisan('crm:apply-merge-plan', ['--file' => $csv])->assertSuccessful();

        $this->assertSame(
            $ganadora->id,
            (int) DB::table('oportunidad')->where('id', $oportunidadSegura)->value('entidad_id'),
            'La pareja segura se aplica.'
        );
        $this->assertNotNull(Entidad::withTrashed()->find($huerfana->id)?->deleted_at);

        $this->assertSame(
            $otraHuerfana->id,
            (int) DB::table('oportunidad')->where('id', $oportunidadInsegura)->value('entidad_id'),
            'La pareja "A REVISAR" no se aplica sin --incluir-inseguras.'
        );
        $this->assertNull(Entidad::withTrashed()->find($otraHuerfana->id)?->deleted_at);

        @unlink($csv);
    }

    #[Test]
    public function el_orden_deja_los_datos_en_la_ganadora_final(): void
    {
        // A gana a B, y C gana a A: el orden tiene que ser A<-B primero y
        // despues C<-A, para que los datos de B terminen en C.
        $a = $this->entidad('CADENA A S.A.S.', '900333333-3');
        $b = $this->entidad('CADENA B', '900333333-3');
        $c = $this->entidad('CADENA C S.A.S.', '900444444-4');

        $oportunidad = $this->oportunidad($b->id);

        $csv = $this->plan([
            // La fila de C<-A va PRIMERO en el CSV a proposito: el orden
            // del archivo no es el orden del merge.
            $this->fila($c->id, 'CADENA C S.A.S.', $a->id, 'CADENA A S.A.S.', 1),
            $this->fila($a->id, 'CADENA A S.A.S.', $b->id, 'CADENA B', 1),
        ]);

        $this->artisan('crm:apply-merge-plan', ['--file' => $csv])->assertSuccessful();

        $this->assertSame(
            $c->id,
            (int) DB::table('oportunidad')->where('id', $oportunidad)->value('entidad_id'),
            'Los datos terminan en la ganadora final de la cadena.'
        );

        $this->assertNotNull(Entidad::withTrashed()->find($a->id)?->deleted_at);
        $this->assertNotNull(Entidad::withTrashed()->find($b->id)?->deleted_at);

        @unlink($csv);
    }

    #[Test]
    public function la_ganadora_hereda_el_dominio_de_la_huerfana(): void
    {
        // El dominio es enrichment: si se pierde con la huerfana, volver
        // aarlo cuesta una consulta al registro publico.
        $ganadora = $this->entidad('ACME S.A.S.', '900123456-7');
        $huerfana = $this->entidad('ACME SA', '900123456-7');

        DB::table('entidad')->where('id', $huerfana->id)->update([
            'dominio' => 'acme.com',
            'red_social_url' => 'https://facebook.com/acme',
        ]);

        $csv = $this->plan([
            $this->fila($ganadora->id, 'ACME S.A.S.', $huerfana->id, 'ACME SA', 1),
        ]);

        $this->artisan('crm:apply-merge-plan', ['--file' => $csv])->assertSuccessful();

        $this->assertSame(
            'acme.com',
            DB::table('entidad')->where('id', $ganadora->id)->value('dominio'),
            'La ganadora hereda el dominio de la huerfana.'
        );

        $this->assertSame(
            'https://facebook.com/acme',
            DB::table('entidad')->where('id', $ganadora->id)->value('red_social_url'),
            'La ganadora hereda la red social de la huerfana.'
        );

        @unlink($csv);
    }

    #[Test]
    public function la_ganadora_no_pierde_el_dominio_que_ya_tenia(): void
    {
        $ganadora = $this->entidad('ACME S.A.S.', '900123456-7');
        $huerfana = $this->entidad('ACME SA', '900123456-7');

        DB::table('entidad')->where('id', $ganadora->id)->update(['dominio' => 'acme-oficial.com']);
        DB::table('entidad')->where('id', $huerfana->id)->update(['dominio' => 'acme-copia.com']);

        $csv = $this->plan([
            $this->fila($ganadora->id, 'ACME S.A.S.', $huerfana->id, 'ACME SA', 1),
        ]);

        $this->artisan('crm:apply-merge-plan', ['--file' => $csv])->assertSuccessful();

        $this->assertSame(
            'acme-oficial.com',
            DB::table('entidad')->where('id', $ganadora->id)->value('dominio'),
            'El dominio que ya tenia la ganadora no se pisa.'
        );

        @unlink($csv);
    }

    #[Test]
    public function una_fila_mal_formada_no_tumba_el_resto_del_plan(): void
    {
        // Un nombre con coma sin comillas rompe la fila (tiene mas campos
        // que el encabezado): se SALTA y se reporta, no se cae el comando.
        $ganadora = $this->entidad('ACME S.A.S.', '900123456-7');
        $huerfana = $this->entidad('ACME SA', '900123456-7');

        $oportunidad = $this->oportunidad($huerfana->id);

        $csv = $this->plan([
            $this->fila($ganadora->id, 'ACME S.A.S.', $huerfana->id, 'ACME SA', 1),
            // La fila rota: un campo de mas.
            $this->fila(999999, 'ROTA, S.A.S.', 999998, 'ROTA', 1).',extra',
        ]);

        $this->artisan('crm:apply-merge-plan', ['--file' => $csv])->assertSuccessful();

        $this->assertSame(
            $ganadora->id,
            (int) DB::table('oportunidad')->where('id', $oportunidad)->value('entidad_id'),
            'La pareja buena se aplica aunque haya una fila rota.'
        );

        $this->assertSame(
            0,
            Entidad::withTrashed()->where('id', 999998)->count(),
            'La fila rota se salta: su entidad ni se toca.'
        );

        @unlink($csv);
    }

    /**
     * A row of the plan.
     */
    private function fila(int $ganadora, string $nombreGanadora, int $huerfana, string $nombreHuerfana, int $seguro): string
    {
        return implode(',', [
            'nombre',
            'CLAVE-'.$ganadora,
            (string) $seguro,
            (string) $ganadora,
            $nombreGanadora,
            (string) $huerfana,
            $nombreHuerfana,
            '1',
            '1',
            '0',
            '1',
            '0',
            '0',
            '0',
            '0',
        ]);
    }

    /**
     * The plan file, with the real header.
     *
     * @param  array<int, string>  $filas
     */
    private function plan(array $filas): string
    {
        $csv = tempnam(sys_get_temp_dir(), 'plan_apply').'.csv';

        file_put_contents($csv, self::ENCABEZADO."\n".implode("\n", $filas)."\n");

        return $csv;
    }

    private function entidad(string $nombre, ?string $nit): Entidad
    {
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => null,
            'nombre' => $nombre,
            'estado' => 'Cliente',
        ]);

        $entidad->forceFill(['nit' => $nit])->save();

        return $entidad;
    }

    private function oportunidad(int $entidadId): int
    {
        return DB::table('oportunidad')->insertGetId([
            'codigo' => 'OP-'.uniqid(),
            'entidad_id' => $entidadId,
            'fecha' => now()->toDateString(),
            'estado' => 'Activa',
            'is_latest' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
