<?php

namespace Tests\Feature\API;

use App\Models\Contacto;
use App\Models\Entidad;
use App\Models\Oportunidad;
use App\Models\Permiso;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The portfolio of a commercial is a PERMISSION.
 *
 * A commercial only sees the companies assigned to him (entidad_usuario).
 * The scope used to live inside applyFilters(), and the repositories only
 * called that when the request carried some other filter: opening the
 * screen WITHOUT filtering showed the whole directory (9.850 contacts,
 * 8.772 companies) to a commercial with two companies.
 *
 * The super administrator is not limited: the filter by brand (the tenant)
 * is what narrows his screen.
 */
class CarteraDelComercialTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(string $rolNombre): Usuario
    {
        $rol = Rol::firstOrCreate(
            ['nombre' => $rolNombre],
            ['estado' => 'Activo']
        );
        Permiso::firstOrCreate(
            ['rol_id' => $rol->id, 'vista' => '*'],
            []
        );

        return Usuario::create([
            'nombre' => 'Usuario '.$rolNombre,
            'email' => strtolower($rolNombre).'-'.uniqid().'@test.com',
            'password_hash' => bcrypt('password123'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);
    }

    private function entidad(string $nombre): Entidad
    {
        return Entidad::create([
            'tipo_persona' => 'Juridica',
            'nombre' => $nombre,
            'estado' => 'Prospecto',
        ]);
    }

    private function oportunidad(Entidad $entidad, string $codigo): void
    {
        DB::table('oportunidad')->insert([
            'codigo' => $codigo,
            'entidad_id' => $entidad->id,
            'fecha' => now()->toDateString(),
            'linea_negocio' => 'Tecnoinnsoft',
            'estado' => 'Activa',
            'is_latest' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    #[Test]
    public function un_comercial_solo_ve_los_contactos_de_su_cartera_sin_filtrar(): void
    {
        $comercial = $this->usuario('Comercial');

        $suya = $this->entidad('Empresa de su cartera');
        $otra = $this->entidad('Empresa de otro comercial');

        $otroComercial = $this->usuario('Comercial');

        DB::table('entidad_usuario')->insert([
            ['usuario_id' => $comercial->id, 'entidad_id' => $suya->id],
            ['usuario_id' => $otroComercial->id, 'entidad_id' => $otra->id],
        ]);

        Contacto::create([
            'entidad_id' => $suya->id,
            'nombres' => 'Suya',
            'apellidos' => 'Contacto',
            'email_contacto' => 'suya@empresa.com',
            'estado' => 'Activo',
        ]);

        Contacto::create([
            'entidad_id' => $otra->id,
            'nombres' => 'Otra',
            'apellidos' => 'Contacto',
            'email_contacto' => 'otra@empresa.com',
            'estado' => 'Activo',
        ]);

        $token = $comercial->createToken('test-token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/contacto');

        $response->assertStatus(200);

        $nombres = array_column($response->json('data.data'), 'nombres');

        $this->assertContains('Suya', $nombres, 'El contacto de su cartera se ve.');
        $this->assertNotContains('Otra', $nombres, 'El contacto de otra cartera NO se ve, aunque no haya filtros.');
    }

    #[Test]
    public function un_comercial_solo_ve_las_empresas_de_su_cartera_sin_filtrar(): void
    {
        $comercial = $this->usuario('Comercial');

        $suya = $this->entidad('Empresa de su cartera');
        $otra = $this->entidad('Empresa de otro comercial');

        $otroComercial = $this->usuario('Comercial');

        DB::table('entidad_usuario')->insert([
            ['usuario_id' => $comercial->id, 'entidad_id' => $suya->id],
            ['usuario_id' => $otroComercial->id, 'entidad_id' => $otra->id],
        ]);

        $token = $comercial->createToken('test-token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/entidad');

        $response->assertStatus(200);

        $nombres = array_column($response->json('data.data'), 'nombre');

        $this->assertContains('Empresa de su cartera', $nombres);
        $this->assertNotContains('Empresa de otro comercial', $nombres, 'El directorio entero no se le muestra a un comercial.');
    }

    #[Test]
    public function un_comercial_solo_ve_las_oportunidades_de_su_cartera(): void
    {
        $comercial = $this->usuario('Comercial');

        $suya = $this->entidad('Empresa de su cartera');
        $otra = $this->entidad('Empresa de otro comercial');

        $otroComercial = $this->usuario('Comercial');

        DB::table('entidad_usuario')->insert([
            ['usuario_id' => $comercial->id, 'entidad_id' => $suya->id],
            ['usuario_id' => $otroComercial->id, 'entidad_id' => $otra->id],
        ]);

        $this->oportunidad($suya, 'OP-SUYA');
        $this->oportunidad($otra, 'OP-OTRA');

        $token = $comercial->createToken('test-token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/oportunidades');

        $response->assertStatus(200);

        $codigos = array_column($response->json('data.data'), 'codigo');

        $this->assertContains('OP-SUYA', $codigos);
        $this->assertNotContains('OP-OTRA', $codigos);
    }

    #[Test]
    public function el_super_administrador_no_limita_por_cartera(): void
    {
        $admin = $this->usuario('SuperAdmin');

        $comercial = $this->usuario('Comercial');
        $suya = $this->entidad('Empresa de un comercial');

        DB::table('entidad_usuario')->insert([
            ['usuario_id' => $comercial->id, 'entidad_id' => $suya->id],
        ]);

        Contacto::create([
            'entidad_id' => $suya->id,
            'nombres' => 'Contacto',
            'apellidos' => 'Prueba',
            'email_contacto' => 'contacto@empresa.com',
            'estado' => 'Activo',
        ]);

        $token = $admin->createToken('test-token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/contacto');

        $response->assertStatus(200);

        $this->assertCount(
            1,
            $response->json('data.data'),
            'El super administrador ve todos los contactos: el filtro por marca es lo que acota su pantalla.'
        );
    }
}
