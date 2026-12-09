<?php

namespace Tests\Feature\API;

use App\Empresas\Infrastructure\Jobs\EnriquecerEmpresaJob;
use App\Models\Entidad;
use App\Models\Permiso;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `complementar-entidad` — the bulk trigger of the directory module.
 *
 * `POST /api/v1/entidad/enriquecer` fires the enrichment for one or many
 * entities: the ones the user selected, or every entity sitting in a given
 * state (the pending homonymias, for instance).
 */
class EntidadEnriquecimientoMasivoTest extends TestCase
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

    private function makeEntidad(string $nombre, string $dominio = 'acmein.com'): Entidad
    {
        return Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900'.random_int(100000, 999999),
            'nombre' => $nombre,
            'dominio' => $dominio,
            'estado' => 'Activo',
        ]);
    }

    #[Test]
    public function it_fires_the_entities_the_user_selected(): void
    {
        Queue::fake();
        $token = $this->authenticate();

        $primera = $this->makeEntidad('ACME S.A.S.');
        $segunda = $this->makeEntidad('OTRA S.A.S.');
        $otra = $this->makeEntidad('NO SELECCIONADA S.A.S.');

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/entidad/enriquecer', [
                'entidad_ids' => [$primera->id, $segunda->id],
            ]);

        $response->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.encolados', 2)
            ->assertJsonPath('data.omitidos', 0)
            ->assertJsonPath('data.entidad_ids', [$primera->id, $segunda->id]);

        Queue::assertPushed(EnriquecerEmpresaJob::class, 2);
        Queue::assertNotPushed(
            EnriquecerEmpresaJob::class,
            fn (EnriquecerEmpresaJob $job): bool => $job->entidadId === $otra->id,
        );
    }

    #[Test]
    public function it_fires_every_entity_in_a_state(): void
    {
        Queue::fake();
        $token = $this->authenticate();

        $pendiente = $this->makeEntidad('PENDIENTE S.A.S.');
        $pendiente->forceFill(['enrichment_status' => 'needs_selection'])->save();
        $otra = $this->makeEntidad('PENDIENTE 2 S.A.S.');
        $otra->forceFill(['enrichment_status' => 'needs_selection'])->save();
        $yaHecha = $this->makeEntidad('HECHA S.A.S.');
        $yaHecha->forceFill(['enrichment_status' => 'enriched'])->save();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/entidad/enriquecer', ['estado' => 'needs_selection']);

        $response->assertStatus(202)
            ->assertJsonPath('data.encolados', 2)
            ->assertJsonPath('data.estado', 'needs_selection');

        Queue::assertPushed(EnriquecerEmpresaJob::class, 2);
        Queue::assertNotPushed(
            EnriquecerEmpresaJob::class,
            fn (EnriquecerEmpresaJob $job): bool => $job->entidadId === $yaHecha->id,
        );
    }

    #[Test]
    public function it_fires_an_entity_without_a_domain_with_its_legal_name(): void
    {
        Queue::fake();
        $token = $this->authenticate();

        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900777888',
            'nombre' => 'ALMACEN ARCE',
            'estado' => 'Activo',
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/entidad/enriquecer', ['entidad_ids' => [$entidad->id]])
            ->assertStatus(202)
            ->assertJsonPath('data.encolados', 1);

        Queue::assertPushed(
            EnriquecerEmpresaJob::class,
            fn (EnriquecerEmpresaJob $job): bool => $job->entidadId === $entidad->id
                && $job->termino === 'ALMACEN ARCE',
        );
    }

    #[Test]
    public function it_needs_something_to_do(): void
    {
        Queue::fake();
        $token = $this->authenticate();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/entidad/enriquecer', [])
            ->assertStatus(422);
    }

    #[Test]
    public function it_reports_the_entities_that_do_not_exist(): void
    {
        Queue::fake();
        $token = $this->authenticate();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/entidad/enriquecer', ['entidad_ids' => [999999]])
            ->assertStatus(202)
            ->assertJsonPath('data.encolados', 0)
            ->assertJsonPath('data.omitidos', 1)
            ->assertJsonPath('data.omitidos_ids', [999999]);
    }

    #[Test]
    public function it_rejects_an_unknown_state(): void
    {
        Queue::fake();
        $token = $this->authenticate();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/entidad/enriquecer', ['estado' => 'inventado'])
            ->assertStatus(422);
    }
}
