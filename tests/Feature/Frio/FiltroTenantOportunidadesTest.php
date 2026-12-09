<?php

namespace Tests\Feature\Frio;

use App\Application\UseCases\Dashboard\GetDashboardUseCase;
use App\Domain\Repositories\OportunidadRepositoryInterface;
use App\Frio\Services\FiltroTenantService;
use App\Models\Contacto;
use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The filter of the brand, at the level of the OPPORTUNITY.
 *
 * The company set of a brand was right: the portfolio is multitenant and a
 * company that worked with both brands is a client of both. But listing
 * the opportunities of those companies put the operation of one brand
 * under the other: a January opportunity of deseguridad showed under
 * tecnoinnsoft, and the same in reverse.
 *
 * So the filter is applied at the level of what is being counted:
 *  - a COMPANY is a client of a brand (the company set);
 *  - an OPPORTUNITY belongs to the brand of its line.
 */
class FiltroTenantOportunidadesTest extends TestCase
{
    use RefreshDatabase;

    private function tenant(string $dominio): Entidad
    {
        return Entidad::create([
            'tipo_persona' => 'Juridica',
            'nombre' => $dominio,
            'dominio' => $dominio,
            'estado' => 'Propia',
        ]);
    }

    private function cliente(string $nombre): Entidad
    {
        return Entidad::create([
            'tipo_persona' => 'Juridica',
            'nombre' => $nombre,
            'estado' => 'Cliente',
        ]);
    }

    private function oportunidad(Entidad $entidad, string $codigo, string $linea, string $fecha): void
    {
        DB::table('oportunidad')->insert([
            'codigo' => $codigo,
            'entidad_id' => $entidad->id,
            'fecha' => $fecha,
            'linea_negocio' => $linea,
            'estado' => 'Activa',
            'is_latest' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function contacto(Entidad $entidad, string $nombre): void
    {
        Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => $nombre,
            'apellidos' => 'Prueba',
            'email_contacto' => str_replace(' ', '.', $nombre).'@empresa.com',
            'estado' => 'Activo',
        ]);
    }

    #[Test]
    public function la_lista_de_oportunidades_de_una_marca_no_trae_las_de_la_otra(): void
    {
        $tis = $this->tenant('tecnoinnsoft.com');
        $safeHealth = $this->tenant('deseguridad.net');

        // A company that worked with BOTH brands: the portfolio is
        // multitenant.
        $ambas = $this->cliente('Las dos marcas');

        $this->oportunidad($ambas, 'OP-SH-1', 'Deseguridad', '2026-01-05');
        $this->oportunidad($ambas, 'OP-TIS-1', 'Tecnoinnsoft', '2026-02-05');

        $repository = app(OportunidadRepositoryInterface::class);

        $codigosTis = $repository
            ->paginate(50, null, ['tenant_id' => $tis->id])
            ->pluck('codigo')
            ->all();

        $this->assertSame(
            ['OP-TIS-1'],
            $codigosTis,
            'La oportunidad de deseguridad no se lista bajo tecnoinnsoft, aunque la empresa '
            .'sea cliente de las dos marcas.'
        );

        $codigosSafeHealth = $repository
            ->paginate(50, null, ['tenant_id' => $safeHealth->id])
            ->pluck('codigo')
            ->all();

        $this->assertSame(
            ['OP-SH-1'],
            $codigosSafeHealth,
            'La oportunidad de tecnoinnsoft no se lista bajo deseguridad.'
        );
    }

    #[Test]
    public function el_dashboard_cuenta_las_oportunidades_de_su_marca(): void
    {
        $tis = $this->tenant('tecnoinnsoft.com');

        $ambas = $this->cliente('Las dos marcas');
        $this->oportunidad($ambas, 'OP-SH-1', 'Deseguridad', now()->startOfYear()->toDateString());
        $this->oportunidad($ambas, 'OP-TIS-1', 'Tecnoinnsoft', now()->startOfYear()->toDateString());

        $dashboard = app(GetDashboardUseCase::class)->execute(tenantId: $tis->id);

        $oportunidadesDelMes = array_sum($dashboard['prospectos']['oportunidades_por_mes']);

        $this->assertSame(
            1,
            $oportunidadesDelMes,
            'El dashboard cuenta una oportunidad: la de tecnoinnsoft. La de deseguridad '
            .'pertenece a la otra marca.'
        );
    }

    #[Test]
    public function el_dashboard_sigue_contando_los_contactos_por_empresa_y_no_por_linea(): void
    {
        $tis = $this->tenant('tecnoinnsoft.com');

        // Client of both brands: its contact counts for both.
        $ambas = $this->cliente('Las dos marcas');
        $this->oportunidad($ambas, 'OP-SH-1', 'Deseguridad', now()->startOfYear()->toDateString());
        $this->oportunidad($ambas, 'OP-TIS-1', 'Tecnoinnsoft', now()->startOfYear()->toDateString());
        $this->contacto($ambas, 'Contacto');

        // Client of the security brand only: TIS does not see it.
        $soloSeguridad = $this->cliente('Solo seguridad');
        $this->oportunidad($soloSeguridad, 'OP-SH-2', 'Deseguridad', now()->startOfYear()->toDateString());
        $this->contacto($soloSeguridad, 'Contacto Solo Seguridad');

        $leadsTis = app(GetDashboardUseCase::class)->execute(tenantId: $tis->id);

        $this->assertSame(
            1,
            $leadsTis['prospectos']['nuevos_leads_mes'],
            'Un contacto no tiene linea: cuenta el de la empresa que es cliente de la marca.'
        );
    }

    #[Test]
    public function una_oportunidad_sin_linea_es_de_la_marca_de_la_casa(): void
    {
        $tis = $this->tenant('tecnoinnsoft.com');

        $empresa = $this->cliente('Empresa con oportunidad sin linea');
        DB::table('oportunidad')->insert([
            'codigo' => 'OP-SIN-LINEA',
            'entidad_id' => $empresa->id,
            'fecha' => now()->toDateString(),
            'linea_negocio' => null,
            'estado' => 'Activa',
            'is_latest' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $codigos = app(OportunidadRepositoryInterface::class)
            ->paginate(50, null, ['tenant_id' => $tis->id])
            ->pluck('codigo')
            ->all();

        $this->assertSame(
            ['OP-SIN-LINEA'],
            $codigos,
            'Una oportunidad sin linea es de la marca de la casa: no puede desaparecer de '
            .'todas las vistas.'
        );
    }

    #[Test]
    public function una_entidad_que_no_es_marca_no_filtra_las_oportunidades(): void
    {
        $cualquiera = $this->cliente('Una empresa cualquiera');

        $this->oportunidad($cualquiera, 'OP-SH-1', 'Deseguridad', '2026-01-05');
        $this->oportunidad($cualquiera, 'OP-TIS-1', 'Tecnoinnsoft', '2026-02-05');

        $codigos = app(OportunidadRepositoryInterface::class)
            ->paginate(50, null, ['tenant_id' => $cualquiera->id])
            ->pluck('codigo')
            ->all();

        $this->assertCount(
            2,
            $codigos,
            'Solo las marcas de la casa limitan la pantalla.'
        );
    }

    #[Test]
    public function el_servicio_distingue_el_nivel_de_empresa_del_nivel_de_oportunidad(): void
    {
        $tis = $this->tenant('tecnoinnsoft.com');

        $ambas = $this->cliente('Las dos marcas');
        $this->oportunidad($ambas, 'OP-SH-1', 'Deseguridad', '2026-01-05');
        $this->oportunidad($ambas, 'OP-TIS-1', 'Tecnoinnsoft', '2026-02-05');

        $servicio = app(FiltroTenantService::class);

        $empresas = Entidad::query();
        $servicio->aplicarEntidades($empresas, $tis->id, 'entidad.id');
        $this->assertSame(
            [$ambas->id],
            $empresas->pluck('id')->all(),
            'La empresa es cliente de tecnoinnsoft: tiene una oportunidad de esa linea.'
        );

        $oportunidades = DB::table('oportunidad');
        $servicio->aplicarOportunidades($oportunidades, $tis->id, 'oportunidad.linea_negocio');
        $this->assertSame(
            ['OP-TIS-1'],
            $oportunidades->pluck('codigo')->all(),
            'La oportunidad listada es la de la linea de la marca.'
        );
    }
}
