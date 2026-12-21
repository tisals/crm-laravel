<?php

namespace Tests\Feature\Auth;

use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Entrar con el TELEFONO.
 *
 * `usuarios` solo tenia el correo: quien no lo recordaba no podia entrar.
 * El telefono es el otro identificador, y la persona escribe en el mismo
 * campo el correo o el movil.
 *
 * El movil se busca NORMALIZADO (+573134941237): el que se guarda es el
 * que se escribe, y el que se busca es siempre el mismo. Un numero que
 * no es un movil colombiano (un fijo de 7 digitos, un "N/A") no sirve
 * como identificador.
 */
class LoginConTelefonoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function usuarioConTelefono(string $telefono = '3134941237'): Usuario
    {
        $rol = Rol::create(['nombre' => 'Comercial', 'estado' => 'Activo']);

        return Usuario::create([
            'nombre' => 'Ana de prueba',
            'email' => 'ana@tecnoinnsoft.dev',
            'telefono' => $telefono,
            'telefono_normalizado' => '+573134941237',
            'password_hash' => bcrypt('correct-horse-battery-staple'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);
    }

    #[Test]
    public function entra_con_el_telefono(): void
    {
        $this->usuarioConTelefono();

        $respuesta = $this->postJson('/api/v1/auth/login', [
            'telefono' => '3134941237',
            'password' => 'correct-horse-battery-staple',
        ]);

        $respuesta->assertOk();
        $respuesta->assertJsonPath('success', true);
        $this->assertNotEmpty($respuesta->json('data.token'));
    }

    #[Test]
    public function el_telefono_se_busca_normalizado(): void
    {
        $this->usuarioConTelefono();

        // Las tres formas de escribir el mismo movil.
        foreach (['3134941237', '+573134941237', '313 494 1237'] as $telefono) {
            Cache::flush();

            $respuesta = $this->postJson('/api/v1/auth/login', [
                'telefono' => $telefono,
                'password' => 'correct-horse-battery-staple',
            ]);

            $respuesta->assertOk();
            $this->assertNotEmpty($respuesta->json('data.token'), "No entro con {$telefono}");
        }
    }

    #[Test]
    public function el_correo_sigue_sirviendo(): void
    {
        $this->usuarioConTelefono();

        $respuesta = $this->postJson('/api/v1/auth/login', [
            'email' => 'ana@tecnoinnsoft.dev',
            'password' => 'correct-horse-battery-staple',
        ]);

        $respuesta->assertOk();
        $this->assertNotEmpty($respuesta->json('data.token'));
    }

    #[Test]
    public function un_telefono_que_no_existe_no_entra(): void
    {
        $this->usuarioConTelefono();

        $respuesta = $this->postJson('/api/v1/auth/login', [
            'telefono' => '3009999999',
            'password' => 'correct-horse-battery-staple',
        ]);

        $respuesta->assertStatus(401);
    }

    #[Test]
    public function un_numero_que_no_es_movil_no_entra(): void
    {
        $this->usuarioConTelefono();

        // Un fijo local de 7 digitos no dice de que ciudad es: el mismo
        // numero existe en varias, asi que no sirve para entrar.
        $respuesta = $this->postJson('/api/v1/auth/login', [
            'telefono' => '5304655',
            'password' => 'correct-horse-battery-staple',
        ]);

        $respuesta->assertStatus(401);
    }

    #[Test]
    public function sin_identificador_no_entra(): void
    {
        $this->usuarioConTelefono();

        $respuesta = $this->postJson('/api/v1/auth/login', [
            'password' => 'correct-horse-battery-staple',
        ]);

        $respuesta->assertStatus(422);
    }

    #[Test]
    public function el_canje_de_mercury_acepta_el_telefono(): void
    {
        $this->usuarioConTelefono();

        $respuesta = $this->postJson('/api/v1/auth/token-exchange', [
            'telefono' => '3134941237',
            'password' => 'correct-horse-battery-staple',
            'X-Internal-Source' => 'mercury',
        ]);

        $respuesta->assertOk();
        $this->assertNotEmpty($respuesta->json('data.token'));
    }

    /**
     * An administrator (the endpoints of users are for admins).
     */
    private function admin(): string
    {
        $rol = \App\Models\Rol::firstOrCreate(['nombre' => 'Admin'], ['estado' => 'Activo']);

        \App\Models\Permiso::firstOrCreate(['rol_id' => $rol->id, 'vista' => '*']);

        $usuario = \App\Models\Usuario::create([
            'nombre' => 'Admin de prueba',
            'email' => 'admin@tecnoinnsoft.dev',
            'password_hash' => bcrypt('correct-horse-battery-staple'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        return $usuario->createToken('test-token')->plainTextToken;
    }

    #[Test]
    public function el_formulario_del_usuario_guarda_el_telefono_normalizado(): void
    {
        $rol = Rol::create(['nombre' => 'Comercial', 'estado' => 'Activo']);

        $respuesta = $this->withHeader('Authorization', 'Bearer '.$this->admin())
            ->postJson('/api/v1/usuarios', [
                'nombre' => 'Con telefono',
                'email' => 'con.telefono@tecnoinnsoft.dev',
                'telefono' => '313 494 1237',
                'password' => 'correct-horse-battery-staple',
                'rol_id' => $rol->id,
                'estado' => 'Activo',
            ]);

        $respuesta->assertStatus(201);

        $this->assertDatabaseHas('usuarios', [
            'email' => 'con.telefono@tecnoinnsoft.dev',
            'telefono' => '313 494 1237',
            'telefono_normalizado' => '+573134941237',
        ]);
    }

    #[Test]
    public function un_telefono_que_ya_esta_en_uso_no_se_repite(): void
    {
        $this->usuarioConTelefono();

        $rol = Rol::create(['nombre' => 'Comercial', 'estado' => 'Activo']);

        $respuesta = $this->withHeader('Authorization', 'Bearer '.$this->admin())
            ->postJson('/api/v1/usuarios', [
                'nombre' => 'Con el mismo telefono',
                'email' => 'otro@tecnoinnsoft.dev',
                'telefono' => '+57 313 494 1237',
                'password' => 'correct-horse-battery-staple',
                'rol_id' => $rol->id,
                'estado' => 'Activo',
            ]);

        $respuesta->assertStatus(422);
        $respuesta->assertJsonValidationErrors('telefono');

        $this->assertSame(0, DB::table('usuarios')->where('email', 'otro@tecnoinnsoft.dev')->count());
    }
}
