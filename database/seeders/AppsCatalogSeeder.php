<?php

namespace Database\Seeders;

use App\Models\App;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AppsCatalogSeeder extends Seeder
{
    /**
     * Seed the canonical apps catalog (15 slugs).
     *
     * Source: hub module manifests (13 modules, including sailus, faro,
     * gestor-proyectos and asistencia) + janus + mercurio = 15 total.
     * Legacy slugs (brp, crm, marketing, wp-plugin, la-llave,
     * mercurio-dual-write) are soft-deleted for traceability.
     *
     * `sailus` is NO LONGER a legacy slug: the name was reclaimed for the
     * SST manuals module (the pantheon of the hub's apps, read as
     * "bienestar y salud"). It used to be the platform's own former name,
     * whose successor is `mercurio` — so the old `sailus -> mercurio`
     * alias is gone with it.
     *
     * `faro` is the board of six indicators: it is an app of the pantheon
     * like the others, and it needs its destination declared for the SSO
     * canje to work.
     *
     * `asistencia` is the staff attendance module. An app OUTSIDE this
     * canonical list is soft-deleted by the next `db:seed` (that is how
     * `sailus` was nearly lost), so registering it here is what makes the
     * registration durable.
     *
     * See: janus-apps-canonicalization SDD change.
     */
    public function run(): void
    {
        $canonical = [
            ['slug' => 'concordia',    'nombre' => 'Concordia'],
            ['slug' => 'fama',         'nombre' => 'Marketing Manager (Fama)'],
            [
                'slug' => 'faro',
                'nombre' => 'FARO',
                'descripcion' => 'Tablero de gestion de seis indicadores.',
                // El destino del SSO lo declara el CATALOGO (una fila por
                // ambiente), como el de Sailus: Mercury arma el redirect
                // desde aca (`{launch_url}/login?code=...`), asi que sin
                // destino no hay canje y el broker responde 401
                // APP_SLUG_MISMATCH.
                //   dev  -> http://localhost:8006
                //   prod -> https://faro.tecnoinnsoft.com/
                // El operador lo declara con FARO_LAUNCH_URL; sin esa
                // variable la app queda SIN destino (la columna es
                // nullable y asi sigue funcionando: solo no hay a donde
                // redirigir el canje).
                'launch_url' => env('FARO_LAUNCH_URL'),
            ],
            [
                'slug' => 'gestor-proyectos',
                // El slug es el `aud` del token SSO: se mantiene estable.
                // Lo que ve el usuario (la card del hub) es `nombre`.
                'nombre' => 'Hecate',
                'descripcion' => 'Gestion de proyectos multiconexion.',
                // El destino del SSO lo declara el CATALOGO (una fila por
                // ambiente): Mercury arma el redirect desde aca
                // (`{launch_url}/login?code=...`), asi que sin destino no hay
                // canje y el broker responde 401 APP_SLUG_MISMATCH.
                //   dev  -> http://localhost:5173
                //   prod -> https://<host-del-gestor>
                // El operador lo declara con GESTOR_PROYECTOS_LAUNCH_URL; sin
                // esa variable la app queda SIN destino (la columna es
                // nullable y asi sigue funcionando: solo no hay a donde
                // redirigir el canje).
                'launch_url' => env('GESTOR_PROYECTOS_LAUNCH_URL'),
            ],
            ['slug' => 'minerva',      'nombre' => 'Minerva CRM'],
            ['slug' => 'numeria',      'nombre' => 'Numeria'],
            ['slug' => 'safe-health',  'nombre' => 'Safe-Health'],
            ['slug' => 'tempus',       'nombre' => 'Tempus'],
            ['slug' => 'tis',          'nombre' => 'TIS'],
            [
                'slug' => 'vesta',
                'nombre' => 'Vesta (Asistencia BRP)',
                'descripcion' => 'Gestion de asistencia del personal.',
                // Vesta ES la app de asistencia BRP: el slug `asistencia`
                // quedo duplicado y fue retirado del catalogo (queda en la
                // lista legacy de abajo, con `replaced_by = vesta`).
                //
                // El destino del SSO lo declara el CATALOGO (una fila por
                // ambiente): Mercury arma el redirect desde aca y el hub
                // deriva el manifiesto.
                //   dev  -> el mismo destino de prod (no hay stack local)
                //   prod -> https://vesta.tecnoinnsoft.com/sso/callback
                // El operador lo declara con VESTA_LAUNCH_URL; sin esa
                // variable la app conserva el destino que ya tenga (la
                // columna es nullable).
                'launch_url' => env('VESTA_LAUNCH_URL'),
            ],
            ['slug' => 'vigil',        'nombre' => 'Vigil'],
            ['slug' => 'janus',        'nombre' => 'Janus Shell (infraestructura)'],
            ['slug' => 'mercurio',     'nombre' => 'Mercurio Gateway (infraestructura)'],
            [
                'slug' => 'sailus',
                'nombre' => 'Sailus (Manuales SST)',
                'descripcion' => 'Manuales SST: matriz de riesgos GTC 45, plan de trabajo y set documental del SG-SST.',
                // El destino del SSO lo declara el CATALOGO (una fila por
                // ambiente): el hub deriva el manifiesto y Mercury arma el
                // redirect_uri desde aca. Es por ambiente porque el modulo
                // se sirve en otro host en cada uno:
                //   dev  -> http://localhost:8005/sso/callback
                //   prod -> https://sailus.tecnoinnsoft.com/sso/callback
                // El operador lo declara con SAILUS_LAUNCH_URL; sin esa
                // variable la app queda SIN destino (la columna es
                // nullable y asi sigue funcionando: solo no hay a donde
                // redirigir el canje).
                'launch_url' => env('SAILUS_LAUNCH_URL'),
            ],
        ];

        $now = now();

        DB::transaction(function () use ($canonical, $now) {
            // Upsert the canonical rows using Eloquent (handles soft-deletes correctly).
            foreach ($canonical as $row) {
                $payload = [
                    'nombre' => $row['nombre'],
                    'tipo' => 'internal',
                    'auth_type' => 'sanctum',
                    'activo' => true,
                    'descripcion' => $row['descripcion'] ?? null,
                    'deleted_at' => null,
                ];

                // A reclaimed slug must not keep the alias of its former
                // owner (the column may not exist on older databases).
                if (Schema::hasColumn('apps', 'replaced_by')) {
                    $payload['replaced_by'] = null;
                }

                // The launch destination lives in the catalog, per
                // environment. `null` means "not declared here" - and it
                // must NOT overwrite a destination an operator already
                // set by hand (the column is nullable on purpose).
                if (Schema::hasColumn('apps', 'launch_url') && ($row['launch_url'] ?? null) !== null) {
                    $payload['launch_url'] = $row['launch_url'];
                }

                App::updateOrCreate(['slug' => $row['slug']], $payload);

                // Insert outbox event for each upserted app (guard: table may not exist yet).
                $this->insertOutboxEvent('app.upserted', [
                    'slug' => $row['slug'],
                    'nombre' => $row['nombre'],
                ]);
            }

            // Soft-delete the legacy slugs. `sailus` is NOT one of them
            // anymore: it was reclaimed for the SST manuals module, and a
            // legacy soft-delete here would take the live app down on
            // every seed.
            //
            // `asistencia` IS one of them: it duplicated `vesta` (same
            // app, same entities). While it stayed in the canonical list
            // above, every `db:seed` resurrected it with `deleted_at =>
            // null` — and the hub's manifest derived a card for it again.
            $legacy = [
                'brp', 'crm', 'marketing', 'wp-plugin', 'la-llave',
                'asistencia',
            ];
            foreach ($legacy as $slug) {
                DB::table('apps')
                    ->where('slug', $slug)
                    ->whereNull('deleted_at')
                    ->update([
                        'deleted_at' => $now,
                        'updated_at' => $now,
                    ]);
            }

            // Handle mercurio dual-write: the old SAIlus mercurio row.
            DB::table('apps')
                ->where('slug', 'mercurio')
                ->where('nombre', 'like', '%SAIlus%')
                ->whereNull('deleted_at')
                ->update([
                    'deleted_at' => $now,
                    'updated_at' => $now,
                ]);

            // Backfill replaced_by for legacy slugs (guard: only if column exists).
            if (Schema::hasColumn('apps', 'replaced_by')) {
                $aliases = [
                    'brp'        => 'vesta',
                    'crm'        => 'minerva',
                    'marketing'  => 'fama',
                    'wp-plugin'  => 'tis',
                    'la-llave'   => 'concordia',
                    // `asistencia` duplicaba la app de asistencia BRP, que
                    // vive bajo el slug canonico `vesta`.
                    'asistencia' => 'vesta',
                ];
                foreach ($aliases as $legacy => $canon) {
                    DB::table('apps')
                        ->where('slug', $legacy)
                        ->whereNull('replaced_by')
                        ->update(['replaced_by' => $canon]);
                }
            }
        });
    }

    private function insertOutboxEvent(string $eventType, array $payload): void
    {
        // Guard: the outbox table may not exist on first deploy (migration runs after seed
        // in fresh-install scenarios). Skip gracefully.
        if (! Schema::hasTable('webhook_outbox')) {
            return;
        }

        DB::table('webhook_outbox')->insert([
            'event_type' => $eventType,
            'payload_json' => json_encode($payload),
            'attempts' => 0,
            'status' => 'pending',
            'next_retry_at' => null,
            'last_error' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
