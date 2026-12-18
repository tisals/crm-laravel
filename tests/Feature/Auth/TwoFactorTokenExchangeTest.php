<?php

namespace Tests\Feature\Auth;

use App\Application\Services\TwoFactorService;
use App\Mail\TwoFactorCodeMail;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * El segundo factor en el canje (el camino que usa Mercury).
 *
 * El canje (`/auth/token-exchange`) es el login del broker: sin codigo NO
 * emite token (manda el codigo por correo y responde que hace falta), y con
 * el codigo entra.
 */
class TwoFactorTokenExchangeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();
    }

    private function usuario(bool $prendido = true): Usuario
    {
        $rol = Rol::create(['nombre' => 'Comercial', 'estado' => 'Activo']);

        return Usuario::create([
            'nombre' => 'Ana de prueba',
            'email' => 'ana@tecnoinnsoft.dev',
            'password_hash' => bcrypt('correct-horse-battery-staple'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
            'two_factor_enabled' => $prendido,
        ]);
    }

    private function codigoEnviado(): ?string
    {
        $codigo = null;
        Mail::assertSent(TwoFactorCodeMail::class, function ($mail) use (&$codigo) {
            $codigo = $mail->codigo;

            return true;
        });

        return $codigo;
    }

    #[Test]
    public function el_canje_sin_codigo_pide_el_codigo_y_no_emite_token(): void
    {
        $this->usuario();

        $respuesta = $this->postJson('/api/v1/auth/token-exchange', [
            'email' => 'ana@tecnoinnsoft.dev',
            'password' => 'correct-horse-battery-staple',
        ]);

        $respuesta->assertStatus(401);
        $respuesta->assertJsonPath('success', false);
        $respuesta->assertJsonPath('error', 'two_factor_required');
        $this->assertArrayNotHasKey('data', $respuesta->json());

        Mail::assertSent(TwoFactorCodeMail::class, 1);
    }

    #[Test]
    public function el_canje_con_el_codigo_correcto_emite_token(): void
    {
        $usuario = $this->usuario();

        $this->postJson('/api/v1/auth/token-exchange', [
            'email' => 'ana@tecnoinnsoft.dev',
            'password' => 'correct-horse-battery-staple',
        ]);
        $codigo = $this->codigoEnviado();

        $respuesta = $this->postJson('/api/v1/auth/token-exchange', [
            'email' => 'ana@tecnoinnsoft.dev',
            'password' => 'correct-horse-battery-staple',
            'code' => $codigo,
        ]);

        $respuesta->assertOk();
        $respuesta->assertJsonPath('success', true);
        $this->assertNotEmpty($respuesta->json('data.token'));
        // El broker (Mercury) tiene que saber que este usuario tiene segundo
        // factor: si no, su cache de canje serviria este token sin codigo.
        $respuesta->assertJsonPath('data.two_factor', true);
    }

    #[Test]
    public function el_canje_con_un_codigo_malo_no_emite_token(): void
    {
        $this->usuario();

        $this->postJson('/api/v1/auth/token-exchange', [
            'email' => 'ana@tecnoinnsoft.dev',
            'password' => 'correct-horse-battery-staple',
        ]);

        $respuesta = $this->postJson('/api/v1/auth/token-exchange', [
            'email' => 'ana@tecnoinnsoft.dev',
            'password' => 'correct-horse-battery-staple',
            'code' => '000000',
        ]);

        $respuesta->assertStatus(401);
        $respuesta->assertJsonPath('error', 'two_factor_required');
    }

    #[Test]
    public function sin_segundo_factor_el_canje_emite_token_como_siempre(): void
    {
        $this->usuario(false);

        $respuesta = $this->postJson('/api/v1/auth/token-exchange', [
            'email' => 'ana@tecnoinnsoft.dev',
            'password' => 'correct-horse-battery-staple',
        ]);

        $respuesta->assertOk();
        $respuesta->assertJsonPath('data.two_factor', false);
        Mail::assertNothingSent();
    }

    #[Test]
    public function el_lanzamiento_sso_no_pide_codigo(): void
    {
        $this->usuario();
        config(['services.mercurio.api_key' => 'clave-de-prueba']);

        // Identidad AFIRMADA por Mercury: no hay contrasena que comparar, y
        // el segundo factor ya quedo resuelto en el login de Mercury.
        $respuesta = $this->postJson('/api/v1/auth/token-exchange', [
            'email' => 'ana@tecnoinnsoft.dev',
        ], [
            'X-Mercurio-Key' => 'clave-de-prueba',
        ]);

        $respuesta->assertOk();
        $respuesta->assertJsonPath('success', true);
        Mail::assertNothingSent();
    }

    #[Test]
    public function la_contrasena_mal_no_pide_codigo_nunca(): void
    {
        $this->usuario();

        $respuesta = $this->postJson('/api/v1/auth/token-exchange', [
            'email' => 'ana@tecnoinnsoft.dev',
            'password' => 'contrasena-que-no-es',
        ]);

        $respuesta->assertStatus(401);
        $respuesta->assertJsonPath('error', 'invalid_credentials');
        Mail::assertNothingSent();
    }

    #[Test]
    public function el_limite_de_envios_no_pide_un_codigo_que_no_se_mando(): void
    {
        $usuario = $this->usuario();

        // El contador queda en el limite (10 envios por hora): a partir de ahi
        // NO se manda otro codigo, asi que el cliente tiene que avisar
        // "espera", no pedir un codigo que no existe.
        Cache::put(
            TwoFactorService::ENVIO_PREFIJO.$usuario->id,
            TwoFactorService::MAX_ENVIOS,
            TwoFactorService::VENTANA_ENVIO,
        );

        $respuesta = $this->postJson('/api/v1/auth/token-exchange', [
            'email' => 'ana@tecnoinnsoft.dev',
            'password' => 'correct-horse-battery-staple',
        ]);

        $respuesta->assertStatus(429);
        $respuesta->assertJsonPath('success', false);
        $respuesta->assertJsonPath('error', 'two_factor_rate_limited');
        // Y no se mando ningun correo (no hay ningun codigo que entregar).
        Mail::assertNothingSent();
    }

    #[Test]
    public function el_codigo_es_de_un_solo_uso(): void
    {
        $usuario = $this->usuario();

        $this->postJson('/api/v1/auth/token-exchange', [
            'email' => 'ana@tecnoinnsoft.dev',
            'password' => 'correct-horse-battery-staple',
        ]);
        $codigo = $this->codigoEnviado();

        $this->assertTrue(TwoFactorService::verificar($usuario, $codigo));
        $this->assertFalse(TwoFactorService::verificar($usuario, $codigo));
    }
}
