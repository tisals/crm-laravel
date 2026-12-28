<?php

namespace Tests\Feature\API;

use App\Models\Contacto;
use App\Models\Entidad;
use App\Models\Permiso;
use App\Models\Rol;
use App\Models\Usuario;
use App\Infrastructure\Webhook\DispatchOutboundWebhookJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Modules\CRM\Models\Oportunidad;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * La unificacion de dos fichas que son la misma empresa: el par con el
 * mismo NIT del registro.
 *
 * Unificar no es borrar una ficha: la que sobrevive se queda con los
 * contactos, las oportunidades y la informacion del enriquecimiento.
 */
class FusionarEntidadesTest extends TestCase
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

    #[Test]
    public function it_moves_the_contacts_the_opportunities_and_the_enrichment_to_the_survivor(): void
    {
        $token = $this->authenticate();

        $ganadora = Entidad::factory()->create([
            'nombre' => 'FACCEL INGENIERIA ELECTRICA',
            'estado' => 'Prospecto',
            'identificacion' => null,
        ]);

        $perdedora = Entidad::factory()->create([
            'nombre' => 'FACCEL',
            'estado' => 'Prospecto',
        ]);

        $contacto = Contacto::factory()->create(['entidad_id' => $perdedora->id]);
        $oportunidad = Oportunidad::factory()->create([
            'entidad_id' => $perdedora->id,
            'contacto_id' => $contacto->id,
        ]);

        // La perdedora es la que tiene los datos del registro.
        $perdedora->forceFill([
            'identificacion' => '9008911950',
            'nit' => '900891195',
            'ciiu_codigo' => '6202',
            'ciiu_codigos' => json_encode(['6202']),
            'clase_riesgo_ul_num' => 2,
            'clase_riesgo_ul_desc' => 'II',
            'sector_economico' => 'Servicios',
            'camara_comercio' => 'Camara de Comercio de Medellin',
            'matricula' => 'MAT-123',
            'dominio' => 'faccel.co',
            'enrichment_status' => 'enriched',
            'enriquecido_at' => now(),
        ])->save();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/entidad/fusionar', [
                'ganadora_id' => $ganadora->id,
                'perdedora_id' => $perdedora->id,
            ]);

        $response->assertStatus(200)->assertJsonPath('success', true);

        $ganadora->refresh();

        // Los contactos y las oportunidades se mueven.
        $this->assertDatabaseHas('contacto', [
            'id' => $contacto->id,
            'entidad_id' => $ganadora->id,
        ]);
        $this->assertDatabaseHas('oportunidad', [
            'id' => $oportunidad->id,
            'entidad_id' => $ganadora->id,
        ]);

        // El enriquecimiento se hereda.
        $this->assertSame('900891195', $ganadora->nit);
        $this->assertSame('9008911950', $ganadora->identificacion);
        $this->assertSame('6202', $ganadora->ciiu_codigo);
        $this->assertSame('II', $ganadora->clase_riesgo_ul_desc);
        $this->assertSame('MAT-123', $ganadora->matricula);
        $this->assertSame('faccel.co', $ganadora->dominio);
        $this->assertSame('enriched', $ganadora->enrichment_status);

        // La perdedora queda enterrada (de forma suave) y suelta la
        // identificacion (que es UNIQUE).
        $this->assertSoftDeleted('entidad', ['id' => $perdedora->id]);
        $this->assertNull($perdedora->fresh()->identificacion);
    }

    #[Test]
    public function it_keeps_the_values_of_the_survivor_and_only_fills_the_gaps(): void
    {
        $token = $this->authenticate();

        $ganadora = Entidad::factory()->create([
            'nombre' => 'CHEIL COLOMBIA',
            'identificacion' => '9010348540',
            'nit' => '901034854',
            'ciiu_codigo' => '2011',
            'dominio' => 'cheil.com',
        ]);

        $perdedora = Entidad::factory()->create([
            'nombre' => 'CHEIL DE COLOMBIA',
            'identificacion' => null,
        ]);

        $perdedora->forceFill([
            'nit' => '901034854',
            'ciiu_codigo' => '9999',
            'matricula' => 'MAT-999',
            'dominio' => 'cheil-otro.com',
        ])->save();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/entidad/fusionar', [
                'ganadora_id' => $ganadora->id,
                'perdedora_id' => $perdedora->id,
            ])
            ->assertStatus(200);

        $ganadora->refresh();

        // Lo que la ganadora ya tenia no se pisa...
        $this->assertSame('9010348540', $ganadora->identificacion);
        $this->assertSame('2011', $ganadora->ciiu_codigo);
        $this->assertSame('cheil.com', $ganadora->dominio);

        // ...y lo que le faltaba lo hereda.
        $this->assertSame('MAT-999', $ganadora->matricula);
    }

    #[Test]
    public function it_lists_only_the_entities_that_share_a_nit_with_another_one(): void
    {
        $token = $this->authenticate();

        $una = Entidad::factory()->create(['nombre' => 'FACCEL', 'nit' => '900891195']);
        $otra = Entidad::factory()->create(['nombre' => 'FACCEL INGENIERIA', 'nit' => '900891195']);
        $sola = Entidad::factory()->create(['nombre' => 'ALGO UNICO', 'nit' => '900000001']);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/entidad?mismo_nit=1');

        $response->assertStatus(200);

        $ids = collect($response->json('data.data'))->pluck('id');

        $this->assertTrue($ids->contains($una->id));
        $this->assertTrue($ids->contains($otra->id));
        $this->assertFalse($ids->contains($sola->id));

        // Cada ficha sabe cual es su gemela (sin eso, la pantalla no
        // puede ofrecer la unificacion).
        $gemela = collect($response->json('data.data'))
            ->firstWhere('id', $una->id)['duplicados'];

        $this->assertCount(1, $gemela);
        $this->assertSame($otra->id, $gemela[0]['id']);
    }

    #[Test]
    public function it_ignores_a_pair_of_duplicates_that_are_not_the_same_company(): void
    {
        $token = $this->authenticate();

        $una = Entidad::factory()->create(['nombre' => 'MARCA', 'nit' => '900935453']);
        $otra = Entidad::factory()->create(['nombre' => 'SOCIEDAD', 'nit' => '900935453']);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/entidad/ignorar-duplicado', ['nit' => '900935453'])
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        // El par sale del filtro de duplicadas...
        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/entidad?mismo_nit=1');

        $ids = collect($response->json('data.data'))->pluck('id');

        $this->assertFalse($ids->contains($una->id));
        $this->assertFalse($ids->contains($otra->id));

        // ...pero sigue estando, en la lista de las ya revisadas. El
        // parametro va como booleano (`true`), que es como lo manda la
        // pantalla.
        $revisadas = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/entidad?mismo_nit=1&verificadas=true');

        $idsRevisadas = collect($revisadas->json('data.data'))->pluck('id');

        $this->assertTrue($idsRevisadas->contains($una->id));
        $this->assertTrue($idsRevisadas->contains($otra->id));

        // Y la decision se puede deshacer: el par vuelve a la lista.
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/entidad/ignorar-duplicado', [
                'nit' => '900935453',
                'revisar' => false,
            ])
            ->assertStatus(200);

        $deVuelta = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/entidad?mismo_nit=1');

        $ids = collect($deVuelta->json('data.data'))->pluck('id');

        $this->assertTrue($ids->contains($una->id));
        $this->assertTrue($ids->contains($otra->id));
    }

    #[Test]
    public function it_pushes_the_snapshot_of_the_two_entities(): void
    {
        // Las apps arman su allowlist con el NIT: si la fusion no empuja
        // el snapshot, el NIT se queda apuntando a la ficha enterrada.
        Queue::fake();

        $token = $this->authenticate();

        $ganadora = Entidad::factory()->create(['nombre' => 'FACCEL', 'identificacion' => null]);
        $perdedora = Entidad::factory()->create(['nombre' => 'FACCEL INGENIERIA']);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/entidad/fusionar', [
                'ganadora_id' => $ganadora->id,
                'perdedora_id' => $perdedora->id,
            ])
            ->assertStatus(200);

        Queue::assertPushed(DispatchOutboundWebhookJob::class, 2);

        Queue::assertPushed(DispatchOutboundWebhookJob::class, function (DispatchOutboundWebhookJob $job) use ($ganadora, $perdedora): bool {
            return $job->data['action'] === 'updated'
                && $job->data['entidad_id'] === $ganadora->id
                && $job->data['snapshot']['identificacion'] !== null;
        });

        Queue::assertPushed(DispatchOutboundWebhookJob::class, function (DispatchOutboundWebhookJob $job) use ($perdedora): bool {
            return $job->data['action'] === 'deleted'
                && $job->data['entidad_id'] === $perdedora->id;
        });
    }

    #[Test]
    public function it_refuses_to_unify_an_entity_with_itself(): void
    {
        $token = $this->authenticate();

        $entidad = Entidad::factory()->create();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/entidad/fusionar', [
                'ganadora_id' => $entidad->id,
                'perdedora_id' => $entidad->id,
            ])
            ->assertStatus(422);

        $this->assertDatabaseHas('entidad', [
            'id' => $entidad->id,
            'deleted_at' => null,
        ]);
    }

    #[Test]
    public function it_does_not_let_a_comercial_unify_an_entity_that_is_not_assigned_to_him(): void
    {
        // El comercial TIENE el permiso (se lo concedió la
        // administracion), pero las fichas no son suyas: unificarlas
        // moveria los contactos y las oportunidades de otra cartera.
        $rol = Rol::create(['nombre' => 'Comercial', 'estado' => 'Activo']);
        Permiso::create(['rol_id' => $rol->id, 'vista' => 'entidad.fusionar']);

        $usuario = Usuario::create([
            'nombre' => 'Comercial User',
            'email' => 'comercial@test.com',
            'password_hash' => bcrypt('password123'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        $token = $usuario->createToken('test-token')->plainTextToken;

        $ganadora = Entidad::factory()->create();
        $perdedora = Entidad::factory()->create();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/entidad/fusionar', [
                'ganadora_id' => $ganadora->id,
                'perdedora_id' => $perdedora->id,
            ])
            ->assertStatus(403);

        $this->assertDatabaseHas('entidad', [
            'id' => $perdedora->id,
            'deleted_at' => null,
        ]);
    }
}
