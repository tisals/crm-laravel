<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Models\Entidad;
use App\Models\Permiso;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\CRM\Models\Contacto;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The preview of a step is the message AS IT WILL GO OUT.
 *
 * The reviewer does not want to read a template with fake values: they
 * want to read the message that a real company will receive, with its
 * qualification, its semaphore and the links that carry its own token.
 */
class FrioPreviewTest extends TestCase
{
    use RefreshDatabase;

    private function authenticate(): string
    {
        $rol = Rol::create(['nombre' => 'Admin', 'estado' => 'Activo']);
        Permiso::create(['rol_id' => $rol->id, 'vista' => '*']);

        $usuario = Usuario::create([
            'nombre' => 'Admin User',
            'email' => 'admin@test.com',
            'password_hash' => bcrypt('password123'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        return $usuario->createToken('test-token')->plainTextToken;
    }

    private function escenario(): array
    {
        $campania = FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'objetivo' => 'Que la empresa se registre.',
            'tope_diario' => 900,
            'activa' => false,
        ]);

        $paso = FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 2,
            'tipo' => 'comercial',
            'espera_dias' => 2,
            'asunto' => 'El {{calificacion}}% de su autoevaluacion',
            'cuerpo' => 'Su autoevaluacion dio {{calificacion}} ({{semaforo}}). Empresa: {{empresa}}. Baja: {{UNSUBSCRIBE_LINK}}.',
            'estado' => 'borrador',
        ]);

        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900111222-3',
            'nombre' => 'ACERO INDUSTRIAL S.A.S.',
            'estado' => 'Prospecto',
            'linea_negocio' => 'Tecnoinnsoft',
        ]);

        $contacto = Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Julian',
            'apellidos' => 'Rincon',
            'email_contacto' => 'sst@aceroindustrial.com',
            'estado' => 'Activo',
        ]);

        $suscriptor = FrioSuscriptor::create([
            'campania_id' => $campania->id,
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'tipo_destinatario' => 'institucional',
            'base_legal' => 'b2b_institucional',
            'autorizacion_estado' => FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
            'estado' => FrioSuscriptor::ESTADO_ACTIVO,
            'calificacion' => 47.5,
            'semaforo' => 'Critico',
            'banda' => 'critico',
        ]);

        return [$campania, $paso, $suscriptor, $entidad, $contacto];
    }

    #[Test]
    public function el_preview_muestra_el_mensaje_real_con_los_datos_del_suscriptor(): void
    {
        $token = $this->authenticate();
        [, $paso, $suscriptor, $entidad] = $this->escenario();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/frio/pasos/'.$paso->id.'/preview', [
                'suscriptor_id' => $suscriptor->id,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            // The real numbers of the company.
            ->assertJsonPath('data.asunto', 'El 47,5% de su autoevaluacion')
            ->assertJsonPath('data.cuerpo', fn (string $cuerpo): bool => str_contains($cuerpo, '47,5')
                && str_contains($cuerpo, 'Critico')
                && str_contains($cuerpo, 'ACERO INDUSTRIAL S.A.S.'));

        // The reviewer knows whose message it is.
        $response->assertJsonPath('data.muestra.nombre', 'ACERO INDUSTRIAL S.A.S.')
            ->assertJsonPath('data.muestra.email', 'sst@aceroindustrial.com')
            ->assertJsonPath('data.muestra.suscriptor_id', $suscriptor->id);
    }

    #[Test]
    public function el_preview_elige_una_muestra_real_cuando_no_se_pide_una(): void
    {
        $token = $this->authenticate();
        [, $paso] = $this->escenario();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/frio/pasos/'.$paso->id.'/preview');

        $response->assertStatus(200)
            ->assertJsonPath('success', true);

        // A real subscriber was picked (there is one in the scenario).
        $this->assertNotNull($response->json('data.muestra.suscriptor_id'));
        $this->assertSame('ACERO INDUSTRIAL S.A.S.', $response->json('data.muestra.nombre'));
    }

    #[Test]
    public function el_preview_no_deja_sin_placeholders_sin_resolver(): void
    {
        $token = $this->authenticate();
        [, $paso, $suscriptor] = $this->escenario();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/frio/pasos/'.$paso->id.'/preview', [
                'suscriptor_id' => $suscriptor->id,
            ]);

        $contenido = $response->json('data.cuerpo').' '.$response->json('data.asunto');

        $this->assertStringNotContainsString('{{', $contenido);
    }

    #[Test]
    public function el_preview_cae_con_datos_de_ejemplo_cuando_no_hay_a_quien_mostrar(): void
    {
        $token = $this->authenticate();

        $campania = FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS',
            'marca' => 'Tecnoinnsoft',
            'tope_diario' => 900,
            'activa' => false,
        ]);

        $paso = FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 1,
            'tipo' => 'comercial',
            'espera_dias' => 0,
            'asunto' => 'Hola {{nombre}}',
            'cuerpo' => 'Su calificacion: {{calificacion}}.',
            'estado' => 'borrador',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/frio/pasos/'.$paso->id.'/preview');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.asunto', 'Hola Nombre Apellido');

        // And it says that it is a sample, not a real message.
        $response->assertJsonPath('data.muestra.real', false);
    }
}
