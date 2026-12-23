<?php

namespace Tests\Feature\Empresas\Application\Services;

use App\Empresas\Application\Services\EnriquecerEmpresaService;
use App\Empresas\Application\Services\ServiceResultStatus;
use App\Empresas\Domain\Ports\McpEmpresaClient;
use App\Empresas\Infrastructure\Mcp\McpEmpresaClientRestFake;
use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * "Dejarla como está y enriquecer".
 *
 * La persona dice: esta es la empresa, con ESTE nombre; tomá el resto
 * de los datos. El registro se resuelve por el NIT que la entidad YA
 * tiene (esa consulta es exacta) y el nombre NO se toca: el
 * enriquecimiento nunca lo sobreescribe.
 *
 * Sin NIT no hay nada que resolver: la empresa queda como está y deja
 * de pedirse en cada reintento ('skipped').
 */
class DejarComoEstaTest extends TestCase
{
    use RefreshDatabase;

    private McpEmpresaClientRestFake $fakeClient;

    private EnriquecerEmpresaService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeClient = $this->app->make(McpEmpresaClient::class);
        $this->assertInstanceOf(McpEmpresaClientRestFake::class, $this->fakeClient);

        $this->service = $this->app->make(EnriquecerEmpresaService::class);
    }

    #[Test]
    public function enriquece_por_el_nit_que_ya_tenia_y_no_toca_el_nombre(): void
    {
        $this->fakeClient->setEnriquecida('900123456', [
            'razon_social' => 'ACME S.A.S.',
            'nit' => '900123456',
            'numero_empleados' => 0,
            'ciiu_codigo' => '6202',
            'ciiu_codigos' => ['6202'],
            'ciiu_descripcion' => 'Desarrollo',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'I',
            'sector_economico' => 'Servicios',
            'fuente_origen' => 'rues',
            'enriquecido_at' => '2026-12-23T10:00:00Z',
            'enriquecimiento_hash' => str_repeat('b', 64),
        ]);

        // El nombre del CRM es el que quiere la persona (puede ser la
        // marca, o el nombre viejo).
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900123456-7',
            'nombre' => 'ACME (LA MARCA)',
        ]);

        // `enrichment_status` no es mass-assignable: se pone aparte.
        $entidad->forceFill(['enrichment_status' => 'needs_selection'])->save();

        $result = $this->service->dejarComoEsta($entidad->id);

        $this->assertSame(ServiceResultStatus::Enriched, $result->status);

        $entidad->refresh();

        $this->assertSame('enriched', $entidad->enrichment_status);
        $this->assertSame('ACME (LA MARCA)', $entidad->nombre, 'El nombre no se toca.');
        $this->assertSame('900123456', $entidad->nit);
        $this->assertSame('6202', $entidad->ciiu_codigo);
        $this->assertNull($entidad->candidatos_json, 'La homonimia queda resuelta.');
    }

    #[Test]
    public function sin_nit_la_empresa_queda_como_esta_y_deja_de_pedirse(): void
    {
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => null,
            'nombre' => 'EMPRESA QUE NO ESTA EN EL REGISTRO',
        ]);

        $entidad->forceFill(['enrichment_status' => 'failed'])->save();

        $result = $this->service->dejarComoEsta($entidad->id);

        $this->assertSame(ServiceResultStatus::Skipped, $result->status);

        $entidad->refresh();

        $this->assertSame('skipped', $entidad->enrichment_status, 'Ya no se vuelve a pedir.');
        $this->assertSame(0, $this->fakeClient->consultarCalls, 'Sin NIT no hay nada que consultar.');
    }

    #[Test]
    public function con_nit_que_el_registro_no_conoce_queda_como_esta(): void
    {
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900999999-1',
            'nombre' => 'EMPRESA CON NIT QUE NO ESTA',
        ]);

        $entidad->forceFill(['enrichment_status' => 'failed'])->save();

        // El fake NO tiene fixture para ese NIT: lanza.
        $result = $this->service->dejarComoEsta($entidad->id);

        // El error del MCP (no un "no encontrado") no es un "dejarla como
        // esta": es un fallo, y la entidad NO se marca como revisada.
        $this->assertSame(ServiceResultStatus::Failed, $result->status);

        $entidad->refresh();

        $this->assertSame('failed', $entidad->enrichment_status);
    }
}
