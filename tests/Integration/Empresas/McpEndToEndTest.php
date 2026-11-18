<?php

namespace Tests\Integration\Empresas;

use App\Models\Entidad;
use App\Models\EntidadEnriquecimiento;
use App\Models\Permiso;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * End-to-end test of the enrichment pipeline against a REAL MCP server.
 *
 * Opt-in: the fixture has to be running first
 *
 *     docker compose -f mcp_server/docker-compose.dev.yml up -d
 *
 * and the test has to be enabled with MCP_E2E=1 (the CI never runs it).
 */
#[Group('mcp-integration')]
class McpEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private function authenticate(): string
    {
        $rol = Rol::create(['nombre' => 'Admin', 'estado' => 'Activo']);
        Permiso::create(['rol_id' => $rol->id, 'vista' => '*']);

        $usuario = Usuario::create([
            'nombre' => 'Admin User',
            'email' => 'admin@test.com',
            'password_hash' => bcrypt('password123'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        return $usuario->createToken('test-token')->plainTextToken;
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('MCP_E2E')) {
            $this->markTestSkipped('MCP_E2E is not set — the MCP fixture is opt-in.');
        }

        $url = (string) config('empresas.mcp_url');

        if ($url === '' || ! $this->mcpIsReachable($url)) {
            $this->markTestSkipped("The MCP server at {$url} is not reachable.");
        }
    }

    /**
     * The REST adapter answers 404 for an unknown path — that is enough to
     * know the server is up.
     */
    private function mcpIsReachable(string $url): bool
    {
        try {
            $response = \Illuminate\Support\Facades\Http::post(
                rtrim($url, '/') . '/tools/buscar_por_dominio',
                ['dominio' => 'ping'],
                ['timeout' => 10],
            );

            return $response->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    #[Test]
    public function it_enriches_an_entity_against_the_real_mcp_server(): void
    {
        $token = $this->authenticate();

        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '8914085845',
            'nombre' => 'FRISBY S.A. BIC',
            'dominio' => 'frisby.com.co',
            'estado' => 'Activo',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/v1/entidad/{$entidad->id}/enriquecer", ['sync' => true]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            // The mock Socrata serves FRISBY S.A. BIC.
            ->assertJsonPath('data.nit', '8914085845')
            ->assertJsonPath('data.razon_social', 'FRISBY S.A. BIC')
            ->assertJsonPath('data.numero_empleados', 4950)
            ->assertJsonPath('data.ciiu_codigo', '5612')
            // The sector comes from the CIIU (division 56 → Terciario).
            ->assertJsonPath('data.sector_economico', 'Terciario')
            ->assertJsonPath('data.fuente_origen', 'socrata');

        $this->assertDatabaseHas('entidad_enriquecimiento', [
            'entidad_id' => $entidad->id,
            'nit' => '8914085845',
            'sector_economico' => 'Terciario',
            'enrichment_status' => 'enriched',
        ]);

        $this->assertSame(
            'enriched',
            EntidadEnriquecimiento::where('entidad_id', $entidad->id)->value('enrichment_status'),
        );
    }
}
