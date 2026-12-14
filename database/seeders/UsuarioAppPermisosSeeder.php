<?php

namespace Database\Seeders;

use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class UsuarioAppPermisosSeeder extends Seeder
{
    /**
     * Grant the admin user wildcard vista for all active apps.
     *
     * Per spec 01-seed-spec.md L11, L53-56: one row per (admin user, app)
     * with vista = '*'. The spec hardcodes usuario_id = 5 (assumes admin
     * is the 5th user created), but that depends on the order of prior
     * seeders (RealDataSeeder, BrandPermissionsSeeder, etc.). Lookup by
     * canonical admin email is more robust.
     *
     * Idempotent: uses updateOrInsert so re-running does not duplicate.
     */
    public function run(): void
    {
        // Resolve the admin by its canonical email.
        //
        // The role is NOT filtered by id: the SuperAdmin role is resolved
        // by NAME (its id depends on the order of the seed), and a lookup
        // with rol_id = 1 found nobody in a database seeded in another
        // order: the admin ended up without the wildcard and the identity
        // bundle came back empty.
        $admin = Usuario::where('email', 'admin@tecnoinnsoft.dev')->first();

        if (! $admin) {
            // Fallback: the user of the SuperAdmin role (by name).
            $superAdmin = Rol::where('nombre', 'SuperAdmin')->first();

            $admin = $superAdmin
                ? Usuario::where('rol_id', $superAdmin->id)->first()
                : null;
        }

        if (! $admin) {
            $this->command?->warn(
                'UsuarioAppPermisosSeeder: admin@tecnoinnsoft.dev not found; skipping wildcard grant.'
            );
            return;
        }

        $now = now();

        $apps = DB::table('apps')
            ->whereNull('deleted_at')
            ->get(['id', 'slug']);

        foreach ($apps as $app) {
            DB::table('usuario_app_permisos')->updateOrInsert(
                ['usuario_id' => $admin->id, 'app_id' => $app->id],
                [
                    'vista' => '*',
                    'created_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'deleted_at' => null,
                ]
            );
        }
    }
}
