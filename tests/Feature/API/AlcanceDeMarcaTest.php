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
 * The scope of a commercial is the BRAND he works.
 *
 * A tenant has its own commercial: the one that has the row of
 * `entidad_usuario` pointing at the entity of the tenant, with a role
 * assigned. That commercial works the brand, so his screen is the screen
 * of the brand: the clients of the brand and the opportunities of its
 * line.
 *
 * Before this, the commercial worked his PORTFOLIO (the companies
 * assigned to him) and, because the portfolio of the house commercial is
 * the whole directory, he saw the operation of both brands.
 */
class AlcanceDeMarcaTest extends TestCase
{
    use RefreshDatabase;

    private const TIS = 'tecnoinnsoft.com';

    private const SEGURIDAD = 'deseguridad.net';

    private function usuario(string $rolNombre, string $email): Usuario
    {
        $rol = Rol::firstOrCreate(['nombre' => $rolNombre], ['estado' => 'Activo']);
        Permiso::firstOrCreate(['rol_id' => $rol->id, 'vista' => '*'], []);

        return Usuario::create([
            'nombre' => 'Usuario '.$email,
            'email' => $email,
            'password_hash' => bcrypt('password123'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);
    }

    /**
     * A brand: the entity that has the apps marked.
     */
    private function tenant(string $dominio, string $nombre): Entidad
    {
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'nombre' => $nombre,
            'dominio' => $dominio,
            'estado' => 'Propia',
        ]);

        DB::table('app_entidad')->insert([
            'app_id' => $this->appId(),
            'entidad_id' => $entidad->id,
            'estado' => 'Activo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $entidad;
    }

    /**
     * One app, shared: what marks an entity as a tenant is the link to
     * the apps, not the app itself.
     *
     * It is looked up every time (not cached in a static): each test
     * rolls the database back, and a cached id would point to a row that
     * no longer exists.
     */
    private function appId(): int
    {
        $existente = DB::table('apps')->orderBy('id')->value('id');

        if ($existente !== null) {
            return (int) $existente;
        }

        return (int) DB::table('apps')->insertGetId([
            'slug' => 'prueba-'.uniqid(),
            'nombre' => 'App de prueba',
            'tipo' => 'internal',
            'auth_type' => 'sanctum',
            'activo' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function cliente(string $nombre, string $linea = null): Entidad
    {
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'nombre' => $nombre,
            'estado' => 'Cliente',
        ]);

        if ($linea !== null) {
            $this->oportunidad($entidad, 'OP-'.uniqid(), $linea);
        }

        Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => $nombre,
            'apellidos' => 'Contacto',
            'email_contacto' => strtolower(str_replace(' ', '.', $nombre)).'-'.uniqid().'@empresa.com',
            'estado' => 'Activo',
        ]);

        return $entidad;
    }

    private function oportunidad(Entidad $entidad, string $codigo, string $linea): void
    {
        DB::table('oportunidad')->insert([
            'codigo' => $codigo,
            'entidad_id' => $entidad->id,
            'fecha' => now()->toDateString(),
            'linea_negocio' => $linea,
            'estado' => 'Activa',
            'is_latest' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function asignar(Usuario $usuario, Entidad $entidad): void
    {
        DB::table('entidad_usuario')->insert([
            'usuario_id' => $usuario->id,
            'entidad_id' => $entidad->id,
        ]);
    }

    #[Test]
    public function el_comercial_de_una_marca_ve_las_oportunidades_de_esa_marca(): void
    {
        $tis = $this->tenant(self::TIS, 'Tecnoinnsoft SAS BIC');
        $seguridad = $this->tenant(self::SEGURIDAD, 'Deseguridad.net');

        $comercial = $this->usuario('Comercial', 'comercial@tis.com');
        $this->asignar($comercial, $tis);

        $deTIS = $this->cliente('Empresa TIS', 'Tecnoinnsoft');
        $deSeguridad = $this->cliente('Empresa Seguridad', 'Deseguridad');

        $this->oportunidad($deSeguridad, 'OP-SEG-1', 'Deseguridad');
        $this->oportunidad($deTIS, 'OP-TIS-1', 'Tecnoinnsoft');

        $token = $comercial->createToken('test-token')->plainTextToken;

        $codigos = array_column(
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->getJson('/api/v1/oportunidades')
                ->json('data.data'),
            'codigo'
        );

        $this->assertContains('OP-TIS-1', $codigos);
        $this->assertNotContains('OP-SEG-1', $codigos, 'El comercial de TIS no ve las oportunidades de seguridad.');
    }

    #[Test]
    public function el_comercial_de_una_marca_ve_los_clientes_de_esa_marca(): void
    {
        $tis = $this->tenant(self::TIS, 'Tecnoinnsoft SAS BIC');

        $comercial = $this->usuario('Comercial', 'comercial@tis.com');
        $this->asignar($comercial, $tis);

        $this->cliente('Empresa TIS', 'Tecnoinnsoft');
        $this->cliente('Empresa Seguridad', 'Deseguridad');

        $token = $comercial->createToken('test-token')->plainTextToken;

        $nombres = array_column(
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->getJson('/api/v1/entidad')
                ->json('data.data'),
            'nombre'
        );

        $this->assertContains('Empresa TIS', $nombres);
        $this->assertNotContains('Empresa Seguridad', $nombres, 'La empresa que solo trabaja con seguridad no es cliente de TIS.');
    }

    #[Test]
    public function el_comercial_de_seguridad_ve_su_marca(): void
    {
        $seguridad = $this->tenant(self::SEGURIDAD, 'Deseguridad.net');
        $this->tenant(self::TIS, 'Tecnoinnsoft SAS BIC');

        $comercial = $this->usuario('Comercial', 'comercial@seguridad.com');
        $this->asignar($comercial, $seguridad);

        $this->cliente('Empresa TIS', 'Tecnoinnsoft');
        $this->cliente('Empresa Seguridad', 'Deseguridad');

        $token = $comercial->createToken('test-token')->plainTextToken;

        $nombres = array_column(
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->getJson('/api/v1/entidad')
                ->json('data.data'),
            'nombre'
        );

        $this->assertContains('Empresa Seguridad', $nombres);
        $this->assertNotContains('Empresa TIS', $nombres);
    }

    #[Test]
    public function un_usuario_con_dos_marcas_es_ambiguo_y_no_tiene_alcance_de_marca(): void
    {
        $tis = $this->tenant(self::TIS, 'Tecnoinnsoft SAS BIC');
        $seguridad = $this->tenant(self::SEGURIDAD, 'Deseguridad.net');

        $comercial = $this->usuario('Comercial', 'ambiguo@tis.com');
        $this->asignar($comercial, $tis);
        $this->asignar($comercial, $seguridad);

        $this->cliente('Empresa TIS', 'Tecnoinnsoft');
        $this->cliente('Empresa Seguridad', 'Deseguridad');

        $token = $comercial->createToken('test-token')->plainTextToken;

        $nombres = array_column(
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->getJson('/api/v1/entidad')
                ->json('data.data'),
            'nombre'
        );

        $this->assertNotContains('Empresa TIS', $nombres, 'Sin una marca definida no se inventa un alcance.');
        $this->assertNotContains('Empresa Seguridad', $nombres);
    }

    #[Test]
    public function el_super_administrador_no_tiene_alcance_de_marca_automatico(): void
    {
        $this->tenant(self::TIS, 'Tecnoinnsoft SAS BIC');

        $admin = $this->usuario('SuperAdmin', 'admin@tecnoinnsoft.dev');

        $this->cliente('Empresa TIS', 'Tecnoinnsoft');
        $this->cliente('Empresa Seguridad', 'Deseguridad');

        $token = $admin->createToken('test-token')->plainTextToken;

        $nombres = array_column(
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->getJson('/api/v1/entidad')
                ->json('data.data'),
            'nombre'
        );

        $this->assertContains('Empresa TIS', $nombres);
        $this->assertContains('Empresa Seguridad', $nombres, 'El super administrador ve todo: el filtro del header acota su pantalla.');
    }

    #[Test]
    public function el_alcance_de_marca_aplica_a_cualquier_rol(): void
    {
        $tis = $this->tenant(self::TIS, 'Tecnoinnsoft SAS BIC');

        // El sistema es multitenant: tambien el de operaciones, el
        // financiero y el administrativo trabajan una marca.
        $operaciones = $this->usuario('Operaciones', 'operaciones@tecnoinnsoft.dev');
        $this->asignar($operaciones, $tis);

        $this->cliente('Empresa TIS', 'Tecnoinnsoft');
        $this->cliente('Empresa Seguridad', 'Deseguridad');

        $token = $operaciones->createToken('test-token')->plainTextToken;

        $nombres = array_column(
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->getJson('/api/v1/entidad')
                ->json('data.data'),
            'nombre'
        );

        $this->assertContains('Empresa TIS', $nombres);
        $this->assertNotContains('Empresa Seguridad', $nombres, 'El alcance de marca no es solo de los comerciales.');
    }

    #[Test]
    public function el_super_administrador_puede_elegir_la_marca_del_encabezado(): void
    {
        $this->tenant(self::TIS, 'Tecnoinnsoft SAS BIC');
        $seguridad = $this->tenant(self::SEGURIDAD, 'Deseguridad.net');

        $admin = $this->usuario('SuperAdmin', 'admin@tecnoinnsoft.dev');

        $this->cliente('Empresa TIS', 'Tecnoinnsoft');
        $this->cliente('Empresa Seguridad', 'Deseguridad');

        $token = $admin->createToken('test-token')->plainTextToken;

        // El filtro del header es la herramienta del super administrador:
        // el es el que puede mirar una marca o la otra.
        $nombres = array_column(
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->getJson('/api/v1/entidad?tenant_id='.$seguridad->id)
                ->json('data.data'),
            'nombre'
        );

        $this->assertContains('Empresa Seguridad', $nombres);
        $this->assertNotContains('Empresa TIS', $nombres);
    }

    #[Test]
    public function un_comercial_no_puede_cambiar_de_marca_con_el_parametro(): void
    {
        $tis = $this->tenant(self::TIS, 'Tecnoinnsoft SAS BIC');
        $seguridad = $this->tenant(self::SEGURIDAD, 'Deseguridad.net');

        $comercial = $this->usuario('Comercial', 'comercial@tis.com');
        $this->asignar($comercial, $tis);

        $this->cliente('Empresa TIS', 'Tecnoinnsoft');
        $this->cliente('Empresa Seguridad', 'Deseguridad');

        $token = $comercial->createToken('test-token')->plainTextToken;

        // El filtro del header NO es del comercial: nombrar otra marca no
        // amplia lo que ve. Su alcance sigue siendo el de su marca.
        $nombres = array_column(
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->getJson('/api/v1/entidad?tenant_id='.$seguridad->id)
                ->json('data.data'),
            'nombre'
        );

        $this->assertNotContains('Empresa Seguridad', $nombres, 'Un comercial no puede leer el portafolio de otra marca.');
        $this->assertContains('Empresa TIS', $nombres, 'Su alcance sigue siendo el de su marca.');
    }

    #[Test]
    public function el_dashboard_del_comercial_es_el_de_su_marca(): void
    {
        $tis = $this->tenant(self::TIS, 'Tecnoinnsoft SAS BIC');

        $comercial = $this->usuario('Comercial', 'comercial@tis.com');
        $this->asignar($comercial, $tis);

        $this->cliente('Empresa TIS', 'Tecnoinnsoft');
        $this->cliente('Empresa Seguridad', 'Deseguridad');

        $token = $comercial->createToken('test-token')->plainTextToken;

        $dashboard = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/dashboard')
            ->json('data');

        $oportunidades = array_sum($dashboard['prospectos']['oportunidades_por_mes']);

        $this->assertSame(
            1,
            $oportunidades,
            'El dashboard del comercial cuenta la oportunidad de SU marca, no la de la otra.'
        );
    }
}
