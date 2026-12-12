<?php

namespace Tests;

use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;

abstract class TestCase extends BaseTestCase
{
    /**
     * Start every test with an empty cache.
     *
     * `MultiAppRbacService` caches the permission verdict
     * (`cache->remember`), and the suite runs with `CACHE_STORE=array`,
     * whose store lives for the whole PROCESS. A verdict computed in one
     * test therefore survives into the next ones, where the users are
     * different rows with different ids: the admin of one class is not
     * the admin of the next, and the stale verdict answers 403.
     *
     * A few tests were already calling `Cache::flush()` by hand; doing it
     * once here makes the whole suite consistent.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    /**
     * Resolve a role by NAME and return its id.
     *
     * The role id is NOT stable across the suite. The seeders create the
     * roles with auto-increment ids, and the test transaction rolls those
     * rows back at the end of the test - but MySQL does NOT roll back the
     * auto-increment counter. The next test class therefore seeds SuperAdmin
     * with a DIFFERENT id (5, 9, 13...), so anything that hardcodes
     * `rol_id = 1` breaks as soon as another class ran first.
     *
     * The seeders already resolve the role by name for exactly this reason
     * (see BrandPermissionsSeeder); this is the same rule, available to the
     * tests.
     */
    protected function rolId(string $nombre = 'SuperAdmin'): int
    {
        $rol = Rol::where('nombre', $nombre)->first();

        if (! $rol) {
            $rol = Rol::create(['nombre' => $nombre, 'estado' => 'Activo']);
        }

        return (int) $rol->id;
    }

    /**
     * Create a Usuario with a Sanctum token for authenticated testing.
     */
    protected function actingAsUsuario(array $overrides = []): array
    {
        $rol = Rol::create([
            'nombre' => $overrides['rol_nombre'] ?? 'Admin',
            'estado' => 'Activo',
        ]);

        unset($overrides['rol_nombre']);

        $usuario = Usuario::create(array_merge([
            'nombre' => 'Test User',
            'email' => fake()->unique()->safeEmail(),
            'password_hash' => bcrypt('password123'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ], $overrides));

        $token = $usuario->createToken('test-token')->plainTextToken;

        return ['usuario' => $usuario, 'token' => $token, 'rol' => $rol];
    }
}
