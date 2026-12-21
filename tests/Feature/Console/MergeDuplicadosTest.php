<?php

namespace Tests\Feature\Console;

use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The merge of two entities that are the same company.
 *
 * The keys of the tables that point at the entity are CASCADE: deleting
 * the orphan takes the app links, the user links and the campaign
 * subscribers with it. So the merge MOVES everything and only then buries
 * the orphan (soft delete).
 */
class MergeDuplicadosTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function el_merge_mueve_todo_y_no_borra_nada(): void
    {
        $ganadora = $this->entidad('ACME S.A.S.', '900123456-7');
        $huerfana = $this->entidad('ACME SA', '900123456-7');

        // Un contacto de cada una (mismo correo: es la misma persona).
        $contactoGanadora = $this->contacto($ganadora->id, 'sst@acme.com', null);
        $contactoHuerfana = $this->contacto($huerfana->id, 'sst@acme.com', 'movil: 222');

        $oportunidad = DB::table('oportunidad')->insertGetId([
            'codigo' => 'OP-'.uniqid(),
            'entidad_id' => $huerfana->id,
            'fecha' => now()->toDateString(),
            'estado' => 'Activa',
            'is_latest' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        [$usuarioId, $appId, $campaniaId] = $this->sembrarPadres();

        DB::table('entidad_usuario')->insert([
            'usuario_id' => $usuarioId,
            'entidad_id' => $huerfana->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('app_entidad')->insert([
            'app_id' => $appId,
            'entidad_id' => $huerfana->id,
            'estado' => 'Activo',
            'fecha_contrato' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // El suscriptor de la campania: lleva un contacto propio (el otro
        // se fusiona con el de la ganadora y se borra).
        $contactoSuscriptor = $this->contacto($huerfana->id, 'gerencia@acme.com', 'tel: 333');

        DB::table('frio_suscriptor')->insert([
            'campania_id' => $campaniaId,
            'entidad_id' => $huerfana->id,
            'contacto_id' => $contactoSuscriptor,
            'tipo_destinatario' => 'institucional',
            'base_legal' => 'b2b_institucional',
            'autorizacion_estado' => 'no_requerida',
            'estado' => 'activo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('crm:merge-entities', [
            'winner' => $ganadora->id,
            'loser' => $huerfana->id,
        ])->expectsConfirmation('¿Aplicar el merge?', 'yes')->assertSuccessful();

        // La oportunidad, el vinculo de app, el de usuario y el
        // suscriptor quedan en la ganadora.
        $this->assertSame($ganadora->id, (int) DB::table('oportunidad')->where('id', $oportunidad)->value('entidad_id'));
        $this->assertSame(1, DB::table('entidad_usuario')->where('entidad_id', $ganadora->id)->count());
        $this->assertSame(1, DB::table('app_entidad')->where('entidad_id', $ganadora->id)->count());
        $this->assertSame(1, DB::table('frio_suscriptor')->where('entidad_id', $ganadora->id)->count());

        // El contacto no se pierde: si la ganadora ya tenia a esa
        // persona, se completan sus campos vacios y se borra el
        // duplicado (no queda huerfano con entidad_id NULL). El contacto
        // aparte del suscriptor tambien se mueve a la ganadora.
        $this->assertSame(
            2,
            DB::table('contacto')->where('entidad_id', $ganadora->id)->count(),
            'Los contactos tienen que quedar en la ganadora.'
        );
        $this->assertSame(
            $ganadora->id,
            (int) DB::table('contacto')->where('id', $contactoSuscriptor)->value('entidad_id'),
            'El contacto del suscriptor se mueve a la ganadora.'
        );

        $this->assertNull(
            DB::table('contacto')->where('id', $contactoHuerfana)->whereNull('entidad_id')->value('id'),
            'Ningun contacto puede quedar huerfano.'
        );

        $this->assertSame(
            'movil: 222',
            DB::table('contacto')->where('id', $contactoGanadora)->value('movil'),
            'El dato que faltaba en la ganadora se completa con el de la huerfana.'
        );

        // La entidad huerfana queda borrada de forma SUAVE: se puede
        // deshacer.
        $this->assertNotNull(Entidad::withTrashed()->find($huerfana->id)?->deleted_at);
    }

    #[Test]
    public function la_ganadora_es_la_que_tiene_forma_juridica_al_final_y_nit(): void
    {
        // La regla del dueno: sobrevive la que tiene la forma juridica
        // AL FINAL del nombre y ademas el NIT.
        //
        // Aqui la copia tiene MAS datos (para que la regla antiga, "la que
        // mas datos tiene", elegiria a la equivocada).
        $conForma = $this->entidad('POLINTER S.A.S.', '900222222-2');
        $copia = $this->entidad('POLINTER', '900222222-2');

        DB::table('oportunidad')->insert([
            'codigo' => 'OP-'.uniqid(),
            'entidad_id' => $copia->id,
            'fecha' => now()->toDateString(),
            'estado' => 'Activa',
            'is_latest' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $csv = tempnam(sys_get_temp_dir(), 'plan').'.csv';

        $this->artisan('crm:plan-merge-duplicados', ['--export' => $csv])->assertSuccessful();

        $filas = array_map('str_getcsv', file($csv, FILE_IGNORE_NEW_LINES));
        $encabezado = array_shift($filas);

        $iGanadora = array_search('id_ganadora', $encabezado, true);
        $iHuerfana = array_search('id_huerfana', $encabezado, true);

        $pareja = null;

        foreach ($filas as $fila) {
            if ((int) $fila[$iGanadora] === $copia->id || (int) $fila[$iHuerfana] === $copia->id) {
                $pareja = $fila;
                break;
            }
        }

        $this->assertNotNull($pareja, 'El grupo tiene que estar en el plan.');

        $this->assertSame(
            (string) $conForma->id,
            (string) $pareja[$iGanadora],
            'Sobrevive la que tiene la forma juridica al final, aunque tenga menos datos.'
        );
        $this->assertSame(
            (string) $copia->id,
            (string) $pareja[$iHuerfana],
            'La copia sin forma juridica es la que se absorbe.'
        );

        @unlink($csv);
    }

    #[Test]
    public function la_ganadora_tiene_que_tener_el_nit(): void
    {
        // Misma forma juridica en las dos, pero solo una tiene el NIT:
        // sobrevive la que lo tiene.
        $conNit = $this->entidad('SERVCIOUNICO S.A.S.', '900333333-3');
        $sinNit = $this->entidad('SERVCIOUNICO S.A.S.', null);

        $csv = tempnam(sys_get_temp_dir(), 'plan').'.csv';

        $this->artisan('crm:plan-merge-duplicados', ['--export' => $csv])->assertSuccessful();

        $filas = array_map('str_getcsv', file($csv, FILE_IGNORE_NEW_LINES));
        $encabezado = array_shift($filas);

        $iGanadora = array_search('id_ganadora', $encabezado, true);
        $iHuerfana = array_search('id_huerfana', $encabezado, true);

        $pareja = null;

        foreach ($filas as $fila) {
            if ((int) $fila[$iGanadora] === $sinNit->id || (int) $fila[$iHuerfana] === $sinNit->id) {
                $pareja = $fila;
                break;
            }
        }

        $this->assertNotNull($pareja, 'El grupo tiene que estar en el plan.');

        $this->assertSame(
            (string) $conNit->id,
            (string) $pareja[$iGanadora],
            'Sobrevive la que tiene el NIT.'
        );

        @unlink($csv);
    }

    #[Test]
    public function el_plan_dice_que_son_duplicados_y_quien_sobrevive(): void
    {
        $conDatos = $this->entidad('POLINTER S.A.S', '900111111-1');
        $copia = $this->entidad('POLINTER SAS', '900111111-1');

        DB::table('oportunidad')->insert([
            'codigo' => 'OP-'.uniqid(),
            'entidad_id' => $conDatos->id,
            'fecha' => now()->toDateString(),
            'estado' => 'Activa',
            'is_latest' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $csv = tempnam(sys_get_temp_dir(), 'plan').'.csv';

        $this->artisan('crm:plan-merge-duplicados', ['--export' => $csv])->assertSuccessful();

        $filas = array_map('str_getcsv', file($csv, FILE_IGNORE_NEW_LINES));

        $encabezado = array_shift($filas);

        $this->assertContains('id_ganadora', $encabezado);
        $this->assertContains('id_huerfana', $encabezado);

        $iGanadora = array_search('id_ganadora', $encabezado, true);
        $iHuerfana = array_search('id_huerfana', $encabezado, true);
        $iMotivo = array_search('motivo', $encabezado, true);

        $pares = array_map(fn ($f) => [$f[$iGanadora], $f[$iHuerfana], $f[$iMotivo]], $filas);

        $this->assertContains(
            [(string) $conDatos->id, (string) $copia->id, 'nit'],
            $pares,
            'El duplicado tiene que aparecer en el plan, con la que tiene mas datos como ganadora.'
        );

        @unlink($csv);
    }

    /**
     * Lo que exigen las llaves foraneas de los vinculos del merge:
     * un rol, un usuario, una app y una campania.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function sembrarPadres(): array
    {
        $rolId = DB::table('roles')->insertGetId([
            'nombre' => 'Asistencia BRP',
            'estado' => 'Activo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $usuarioId = DB::table('usuarios')->insertGetId([
            'nombre' => 'Responsable BRP',
            'email' => 'brp@test.com',
            'password_hash' => bcrypt('secret'),
            'rol_id' => $rolId,
            'estado' => 'Activo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $appId = DB::table('apps')->insertGetId([
            'slug' => 'vesta',
            'nombre' => 'Vesta (Asistencia BRP)',
            'tipo' => 'internal',
            'auth_type' => 'sanctum',
            'activo' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $campaniaId = DB::table('frio_campania')->insertGetId([
            'nombre' => 'TIS-200',
            'codigo' => 'TIS-200',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$usuarioId, $appId, $campaniaId];
    }

    private function entidad(string $nombre, ?string $nit): Entidad
    {
        // `identificacion` lleva un indice UNICO: dos copias de la misma
        // empresa no pueden llevar el mismo numero ahi (en la base real la
        // segunda copia lo tiene vacio). El plan de duplicados agrupa por
        // `nit`, que NO es unico: es la columna del enriquecimiento.
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => null,
            'nombre' => $nombre,
            'estado' => 'Cliente',
        ]);

        $entidad->forceFill(['nit' => $nit])->save();

        return $entidad;
    }

    private function contacto(int $entidadId, string $email, ?string $movil): int
    {
        return DB::table('contacto')->insertGetId([
            'entidad_id' => $entidadId,
            'nombres' => 'Ana',
            'apellidos' => 'Restrepo',
            'email_contacto' => $email,
            'movil' => $movil,
            'estado' => 'Activo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
