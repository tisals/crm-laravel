<?php

namespace Tests\Feature\Frio;

use App\Models\Entidad;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The assignment of the companies to the commercials.
 *
 * The assignment used to be a round-robin of the seeder: the companies
 * were handed out in rounds of 634 to three commercials, because the
 * seeder counted an index. It was arithmetic, not a decision.
 *
 * And it is MULTITENANT: a company can be in the portfolio of more than
 * one commercial, one per brand. The 2.030 companies that worked with
 * deseguridad are of both brands, and they stay in BOTH portfolios.
 */
class AsignarComercialesTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(string $email): Usuario
    {
        $rol = Rol::firstOrCreate(['nombre' => 'Comercial'], ['estado' => 'Activo']);

        return Usuario::create([
            'nombre' => $email,
            'email' => $email,
            'password_hash' => bcrypt('password'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);
    }

    private function entidad(string $nombre): Entidad
    {
        return Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900-'.uniqid(),
            'nombre' => $nombre,
            'estado' => 'Prospecto',
            'linea_negocio' => 'Tecnoinnsoft',
        ]);
    }

    private function oportunidad(Entidad $entidad, string $linea): void
    {
        $pipeline = \Modules\CRM\Models\Pipeline::firstOrCreate(
            ['codigo' => 'FRIO_TIS'],
            ['nombre' => 'Contacto frío TIS', 'habilitado' => true],
        );

        DB::table('oportunidad')->insert([
            'entidad_id' => $entidad->id,
            'codigo' => 'TIS-'.uniqid(),
            'fecha' => now()->subDays(rand(1, 30))->toDateString(),
            'estado' => 'Activa',
            'pipeline_id' => $pipeline->id,
            'linea_negocio' => $linea,
            'fuente_canal' => 'Frio',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function carterasDe(Entidad $entidad): array
    {
        $ids = DB::table('entidad_usuario')
            ->where('entidad_id', $entidad->id)
            ->pluck('usuario_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        sort($ids);

        return $ids;
    }

    #[Test]
    public function una_empresa_de_una_marca_queda_en_una_cartera(): void
    {
        $tecnoinnsoft = $this->usuario('innovacionydesarrollo.tis@gmail.com');
        $deseguridad = $this->usuario('direccion.tis@gmail.com');

        $entidad = $this->entidad('SOLO TECNOINNSOFT');
        $this->oportunidad($entidad, 'Tecnoinnsoft');

        $this->artisan('crm:asignar-comerciales', [
            '--tecnoinnsoft' => $tecnoinnsoft->email,
            '--deseguridad' => $deseguridad->email,
        ])->assertSuccessful();

        $this->assertSame([$tecnoinnsoft->id], $this->carterasDe($entidad));
    }

    #[Test]
    public function una_empresa_de_las_dos_marcas_queda_en_las_dos_carteras(): void
    {
        $tecnoinnsoft = $this->usuario('innovacionydesarrollo.tis@gmail.com');
        $deseguridad = $this->usuario('direccion.tis@gmail.com');

        $entidad = $this->entidad('DE LAS DOS MARCAS');
        $this->oportunidad($entidad, 'Tecnoinnsoft');
        $this->oportunidad($entidad, 'Deseguridad');

        $this->artisan('crm:asignar-comerciales', [
            '--tecnoinnsoft' => $tecnoinnsoft->email,
            '--deseguridad' => $deseguridad->email,
        ])->assertSuccessful();

        // The MULTITENANT part: the company is in the two portfolios.
        $this->assertSame([$tecnoinnsoft->id, $deseguridad->id], $this->carterasDe($entidad));
    }

    #[Test]
    public function el_reparto_por_turno_se_reemplaza_por_la_linea(): void
    {
        $tecnoinnsoft = $this->usuario('innovacionydesarrollo.tis@gmail.com');
        $deseguridad = $this->usuario('direccion.tis@gmail.com');
        $otro = $this->usuario('servicioalcliente.tis@gmail.com');

        $entidad = $this->entidad('EMPRESA');
        $this->oportunidad($entidad, 'Tecnoinnsoft');

        // The round-robin of the seeder left it with a commercial that
        // has nothing to do with it.
        DB::table('entidad_usuario')->insert([
            'entidad_id' => $entidad->id,
            'usuario_id' => $otro->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('crm:asignar-comerciales', [
            '--tecnoinnsoft' => $tecnoinnsoft->email,
            '--deseguridad' => $deseguridad->email,
        ])->assertSuccessful();

        $this->assertSame([$tecnoinnsoft->id], $this->carterasDe($entidad));
    }

    #[Test]
    public function las_empresas_de_la_casa_no_se_tocan(): void
    {
        $tecnoinnsoft = $this->usuario('innovacionydesarrollo.tis@gmail.com');
        $deseguridad = $this->usuario('direccion.tis@gmail.com');
        $admin = $this->usuario('admin@tecnoinnsoft.dev');

        $propia = $this->entidad('DESEGURIDAD NET');
        $propia->estado = 'Propia';
        $propia->save();

        DB::table('entidad_usuario')->insert([
            'entidad_id' => $propia->id,
            'usuario_id' => $admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('crm:asignar-comerciales', [
            '--tecnoinnsoft' => $tecnoinnsoft->email,
            '--deseguridad' => $deseguridad->email,
        ])->assertSuccessful();

        // The own house is not a commercial's portfolio.
        $this->assertSame([$admin->id], $this->carterasDe($propia));
    }

    #[Test]
    public function el_modo_solo_devuelve_la_cartera_de_uno_sin_tocar_los_demas(): void
    {
        // Es el modo de RECUPERACION: cuando una cartera se pierde (un
        // reset de la base), se le devuelve a esa persona sin moverle el
        // trabajo a los otros.
        $tecnoinnsoft = $this->usuario('innovacionydesarrollo.tis@gmail.com');
        $deseguridad = $this->usuario('direccion.tis@gmail.com');
        $otro = $this->usuario('servicioalcliente.tis@gmail.com');

        $entidad = $this->entidad('EMPRESA DE LA LINEA');
        $this->oportunidad($entidad, 'Tecnoinnsoft');

        // El otro comercial ya tiene su cartera: no se le toca.
        DB::table('entidad_usuario')->insert([
            'entidad_id' => $entidad->id,
            'usuario_id' => $otro->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('crm:asignar-comerciales', [
            '--tecnoinnsoft' => $tecnoinnsoft->email,
            '--deseguridad' => $deseguridad->email,
            '--solo' => $tecnoinnsoft->email,
        ])->assertSuccessful();

        $cartera = $this->carterasDe($entidad);

        $this->assertContains($tecnoinnsoft->id, $cartera, 'Al usuario pedido se le devuelve su cartera.');
        $this->assertContains($otro->id, $cartera, 'La cartera del otro comercial NO se toca.');
        $this->assertNotContains($deseguridad->id, $cartera, 'En el modo SOLO no se reparte a los demas.');
    }
}
