<?php

namespace Tests\Feature\Frio;

use App\Frio\Services\FiltroTenantService;
use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The filter by TENANT.
 *
 * An entity is a company of the directory; a tenant is the brand that
 * has the apps marked. The filter of the header answers "how is this
 * brand's operation going", and the two must not be confused: filtering
 * the screen by one company is a different thing, and it is the filter
 * of each screen.
 */
class FiltroTenantServiceTest extends TestCase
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

    private function oportunidad(Entidad $entidad, ?string $linea): void
    {
        DB::table('oportunidad')->insert([
            'codigo' => 'OP-'.uniqid(),
            'entidad_id' => $entidad->id,
            'fecha' => now()->toDateString(),
            'linea_negocio' => $linea,
            'estado' => 'Activa',
            'is_latest' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    #[Test]
    public function la_marca_de_seguridad_ve_solo_las_empresas_que_trabajaron_con_ella(): void
    {
        $safeHealth = $this->tenant('deseguridad.net');

        $soloSeguridad = $this->cliente('Solo seguridad');
        $ambas = $this->cliente('Las dos marcas');
        $soloTis = $this->cliente('Solo TIS');
        $sinHistoria = $this->cliente('Prospecto nuevo');

        $this->oportunidad($soloSeguridad, 'Deseguridad');
        $this->oportunidad($ambas, 'Deseguridad');
        $this->oportunidad($ambas, 'Tecnoinnsoft');
        $this->oportunidad($soloTis, 'Tecnoinnsoft');
        $this->oportunidad($sinHistoria, null);

        $query = Entidad::query()->whereIn('id', [
            $soloSeguridad->id, $ambas->id, $soloTis->id, $sinHistoria->id,
        ]);

        app(FiltroTenantService::class)->aplicarEntidades($query, $safeHealth->id, 'entidad.id');

        $this->assertEqualsCanonicalizing(
            [$soloSeguridad->id, $ambas->id],
            $query->pluck('id')->all(),
            'La marca de seguridad ve sus clientes, no los del directorio entero.'
        );
    }

    #[Test]
    public function la_marca_tis_ve_sus_clientes_y_los_prospectos_sin_historia(): void
    {
        $tis = $this->tenant('tecnoinnsoft.com');

        $soloSeguridad = $this->cliente('Solo seguridad');
        $ambas = $this->cliente('Las dos marcas');
        $soloTis = $this->cliente('Solo TIS');
        $sinHistoria = $this->cliente('Prospecto nuevo');

        $this->oportunidad($soloSeguridad, 'Deseguridad');
        $this->oportunidad($ambas, 'Deseguridad');
        $this->oportunidad($ambas, 'Tecnoinnsoft');
        $this->oportunidad($soloTis, 'Tecnoinnsoft');
        $this->oportunidad($sinHistoria, null);

        $query = Entidad::query()->whereIn('id', [
            $soloSeguridad->id, $ambas->id, $soloTis->id, $sinHistoria->id,
        ]);

        app(FiltroTenantService::class)->aplicarEntidades($query, $tis->id, 'entidad.id');

        $this->assertEqualsCanonicalizing(
            [$ambas->id, $soloTis->id, $sinHistoria->id],
            $query->pluck('id')->all(),
            'TIS es la marca de la casa: ve sus clientes y las empresas sin historia, '
            .'porque un prospecto capturado hoy todavÃ­a no tiene oportunidad. '
            .'Lo que no ve es la empresa que solo trabajÃ³ con la otra marca.'
        );
    }

    #[Test]
    public function una_entidad_que_no_es_marca_no_filtra_nada(): void
    {
        $cualquiera = $this->cliente('Una empresa cualquiera');
        $this->oportunidad($cualquiera, 'Tecnoinnsoft');

        $otra = $this->cliente('Otra empresa');
        $this->oportunidad($otra, 'Deseguridad');

        $query = Entidad::query();
        app(FiltroTenantService::class)->aplicarEntidades($query, $cualquiera->id, 'entidad.id');

        $this->assertGreaterThanOrEqual(
            2,
            $query->count(),
            'Solo las marcas de la casa limitan la pantalla.'
        );
    }
}
