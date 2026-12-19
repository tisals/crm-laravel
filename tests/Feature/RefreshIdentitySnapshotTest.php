<?php

namespace Tests\Feature;

use App\Application\UseCases\Me\RefreshUserIdentitySnapshotUseCase;
use App\Models\Usuario;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * El refresh del snapshot tiene que RECOMPUTAR el bundle.
 *
 * Servia el snapshot que pretendia refrescar (fresco: 26 h) y el bundle
 * cacheado (5 min), y re-guardaba el mismo payload: el comando no podia
 * aplicar un cambio de las reglas (el alcance del super administrador,
 * por ejemplo). Era la herramienta que el operador usa para propagar un
 * cambio de identidad, y no propagaba nada.
 */
class RefreshIdentitySnapshotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Cache::flush();

        // The webhook to Mercury is not part of this test (it would leave
        // the machine).
        config(['webhook.personas_snapshot.enabled' => false]);
    }

    #[Test]
    public function el_refresh_recalcula_el_bundle_aunque_el_snapshot_estiga_fresco(): void
    {
        $admin = Usuario::where('email', 'admin@tecnoinnsoft.dev')->first();
        $this->assertNotNull($admin, 'El admin debe existir tras el seed');

        // A snapshot with the WRONG content but FRESH (is_stale = 0,
        // computed_at = now): the path the refresh used to serve.
        DB::table('user_identity_snapshot')->updateOrInsert(
            ['user_id' => $admin->id],
            [
                'payload' => json_encode([
                    'user' => ['id' => $admin->id],
                    'apps' => [],
                    'tenants' => [],
                    'permisos' => [],
                    'scope_label' => 'v5',
                ]),
                'scope_label' => 'v5',
                'computed_at' => now(),
                'is_stale' => false,
            ]
        );

        $result = app(RefreshUserIdentitySnapshotUseCase::class)->execute();

        $this->assertContains((int) $admin->id, $result['user_ids']);

        $payload = json_decode(
            DB::table('user_identity_snapshot')->where('user_id', $admin->id)->value('payload'),
            true
        );

        $this->assertNotEmpty(
            $payload['apps'] ?? [],
            'El refresh tiene que recomputar el bundle: no puede servir el snapshot viejo'
        );
        $this->assertNotEmpty(
            $payload['tenants'] ?? [],
            'El bundle recomputado tiene que traer los tenants'
        );
    }

    #[Test]
    public function el_refresh_tambien_olvida_el_bundle_cacheado(): void
    {
        $admin = Usuario::where('email', 'admin@tecnoinnsoft.dev')->first();
        $this->assertNotNull($admin);

        // A cached bundle with the OLD content (5 min TTL).
        Cache::put(
            "auth:me:identity:{$admin->id}:v5",
            ['user' => ['id' => $admin->id], 'apps' => [], 'tenants' => []],
            300
        );

        app(RefreshUserIdentitySnapshotUseCase::class)->execute();

        $cached = Cache::get("auth:me:identity:{$admin->id}:v5");

        $this->assertIsArray($cached, 'El bundle cacheado debe existir de nuevo');
        $this->assertNotEmpty(
            $cached['apps'] ?? [],
            'El bundle cacheado debe ser el recomputado, no el viejo'
        );
    }
}
