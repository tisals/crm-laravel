<?php

namespace Tests\Feature\Auth;

use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * El segundo factor por correo.
 *
 * Con el factor prendido, el primer intento NO emite token: manda el codigo
 * por correo y responde que hace falta. El reintento con el codigo entra.
 */
class TwoFactorLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();
    }

    private function usuarioConDosFactores(bool $prendido = true): Usuario
    {
        $rol = Rol::create(['nombre' => 'Comercial', 'estado' => 'Activo']);
        $usuario = Usuario::create([
            'nombre' => 'Ana de prueba',
            'email' => 'ana@tecnoinnsoft.dev',
            'password_hash' => bcrypt('correct-horse-battery-staple'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
            'two_factor_enabled' => $prendido,
        ]);

        return $usuario;
    }

    #[Test]
    public function sin_segundo_factor_el_login_responde_como_siempre(): void
    {
        $this->usuarioConDosFactores(false);

        $respuesta = $this->postJson('/api/v1/auth/login', [
            'email' => 'ana@tecnoinnsoft.dev',
            'password' => 'correct-horse-battery-staple',
        ]);

        $respuesta->assertOk();
        $respuesta->assertJsonPath('success', true);
        $this->assertNotEmpty($respuesta->json('data.token'));
    }

    #[Test]
    public function con_el_factor_prendido_el_primer_intento_pide_el_codigo_y_no_emite_token(): void
    {
        $this->usuarioConDosFactores();

        $respuesta = $this->postJson('/api/v1/auth/login', [
            'email' => 'ana@tecnoinnsoft.dev',
            'password' => 'correct-horse-battery-staple',
        ]);

        $respuesta->assertStatus(401);
        $respuesta->assertJsonPath('success', false);
        $respuesta->assertJsonPath('error', 'two_factor_required');
        $this->assertArrayNotHasKey('data', $respuesta->json());

        // El codigo salio por correo.
        Mail::assertSent(\App\Mail\TwoFactorCodeMail::class, 1);
    }

    #[Test]
    public function con_el_codigo_correcto_el_login_responde_como_siempre(): void
    {
        $usuario = $this->usuarioConDosFactores();

        // El primer intento deja el codigo guardado (el mail es falso: el
        // servicio lo genero y lo guardo igual).
        $this->postJson('/api/v1/auth/login', [
            'email' => 'ana@tecnoinnsoft.dev',
            'password' => 'correct-horse-battery-staple',
        ]);

        // El codigo esta hasheado en la cache: no se puede leer. Se prueba
        // con el camino real (verificar) y con un codigo equivocado.
        $this->assertFalse(\App\Application\Services\TwoFactorService::verificar($usuario, '000000'));

        // El codigo valido: se toma del mail enviado (el mailable lo lleva).
        $codigo = null;
        Mail::assertSent(\App\Mail\TwoFactorCodeMail::class, function ($mail) use (&$codigo) {
            $codigo = $mail->codigo;

            return true;
        });

        $respuesta = $this->postJson('/api/v1/auth/login', [
            'email' => 'ana@tecnoinnsoft.dev',
            'password' => 'correct-horse-battery-staple',
            'code' => $codigo,
        ]);

        $respuesta->assertOk();
        $respuesta->assertJsonPath('success', true);
        $this->assertNotEmpty($respuesta->json('data.token'));
    }

    #[Test]
    public function el_codigo_es_de_un_solo_uso(): void
    {
        $usuario = $this->usuarioConDosFactores();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'ana@tecnoinnsoft.dev',
            'password' => 'correct-horse-battery-staple',
        ]);

        $codigo = null;
        Mail::assertSent(\App\Mail\TwoFactorCodeMail::class, function ($mail) use (&$codigo) {
            $codigo = $mail->codigo;

            return true;
        });

        $this->assertTrue(\App\Application\Services\TwoFactorService::verificar($usuario, $codigo));
        $this->assertFalse(\App\Application\Services\TwoFactorService::verificar($usuario, $codigo));
    }

    #[Test]
    public function la_contrasena_mal_no_pide_codigo_nunca(): void
    {
        $this->usuarioConDosFactores();

        $respuesta = $this->postJson('/api/v1/auth/login', [
            'email' => 'ana@tecnoinnsoft.dev',
            'password' => 'contrasena-que-no-es',
        ]);

        $respuesta->assertStatus(401);
        $this->assertNotSame('two_factor_required', $respuesta->json('error'));
        Mail::assertNothingSent();
    }
}
