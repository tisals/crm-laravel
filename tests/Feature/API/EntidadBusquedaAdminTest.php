<?php

namespace Tests\Feature\API;

use App\Models\Entidad;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * El buscador de empresas de la ficha de usuario.
 *
 * Vincular una cuenta a una empresa es una accion de ADMINISTRACION: hay
 * que encontrar la empresa por nombre o NIT, y normalmente NO esta en la
 * cartera de quien administra (el cliente de un cliente no es su cliente).
 *
 * El DIRECTORIO, en cambio, es la lista de trabajo del comercial: esa
 * sigue con su alcance, que es un permiso y no una comodidad.
 */
class EntidadBusquedaAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $this->seed(\Database\Seeders\PermisoSeeder::class);
    }

    /**
     * Un comercial de la casa SIN cartera (no tiene entidades vinculadas).
     */
    private function comercial(string $email = 'comercial@tecnoinnsoft.dev'): Usuario
    {
        $rol = Rol::where('nombre', 'Comercial')->firstOrFail();

        return Usuario::create([
            'nombre' => 'Comercial de prueba',
            'email' => $email,
            'password_hash' => bcrypt('correct-horse-battery-staple'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);
    }

    private function token(Usuario $usuario): string
    {
        return $usuario->createToken('test-token')->plainTextToken;
    }

    private function empresa(): Entidad
    {
        return Entidad::create([
            'tipo_persona' => 'Juridica',
            'nombre' => 'AVAL VALOR COMPARTIDO S.A.S.',
            'identificacion' => '900123456',
            'estado' => 'Cliente',
        ]);
    }

    #[Test]
    public function el_buscador_de_la_ficha_de_usuario_encuentra_cualquier_empresa(): void
    {
        $this->empresa();
        $comercial = $this->comercial();

        $respuesta = $this->withHeader('Authorization', 'Bearer '.$this->token($comercial))
            ->getJson('/api/v1/entidad?search=AVAL&para_usuarios=1');

        $respuesta->assertOk();
        $this->assertGreaterThan(0, (int) $respuesta->json('data.total'), 'El buscador de la ficha tiene que encontrar la empresa.');
    }

    #[Test]
    public function el_directorio_conserva_el_alcance_del_comercial(): void
    {
        $this->empresa();
        $comercial = $this->comercial();

        // Sin el parametro es el DIRECTORIO: la lista de trabajo del
        // comercial, que con la cartera vacia no muestra nada.
        $respuesta = $this->withHeader('Authorization', 'Bearer '.$this->token($comercial))
            ->getJson('/api/v1/entidad?search=AVAL');

        $respuesta->assertOk();
        $this->assertSame(0, (int) $respuesta->json('data.total'), 'El directorio conserva el alcance del comercial.');
    }

    #[Test]
    public function un_rol_sin_administrar_usuarios_no_consigue_el_directorio_completo(): void
    {
        $this->empresa();

        // El rol Cliente consulta, no administra: no puede usar el buscador
        // de administracion.
        $rolCliente = Rol::where('nombre', 'Cliente')->firstOrFail();
        $cliente = Usuario::create([
            'nombre' => 'Cliente de prueba',
            'email' => 'cliente@tecnoinnsoft.dev',
            'password_hash' => bcrypt('correct-horse-battery-staple'),
            'rol_id' => $rolCliente->id,
            'estado' => 'Activo',
        ]);

        $respuesta = $this->withHeader('Authorization', 'Bearer '.$this->token($cliente))
            ->getJson('/api/v1/entidad?search=AVAL&para_usuarios=1');

        $respuesta->assertOk();
        $this->assertSame(0, (int) $respuesta->json('data.total'), 'Un cliente no administra usuarios: no ve el directorio completo.');
    }
}
