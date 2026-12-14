<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\CopiaCampanaTis;
use App\Frio\Services\ResolverPlantillasService;
use App\Frio\Services\TokenTrackingService;
use App\Models\Entidad;
use App\Models\Permiso;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\CRM\Models\Contacto;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The copy of the TIS campaign, read the way the recipient reads it.
 *
 * The copy is data, so nobody reviews it with a type checker: it is reviewed
 * in the preview screen. These tests are the ones that catch what the eye
 * misses: a placeholder that resolves to nothing (the sender title that was
 * NULL left "Desde Equipo Tis ()" in every message AND blocked every send),
 * a name that the registry stores as "N/A", a counter that says "1 veces",
 * or a link of 400 characters shown as the text of the link.
 */
class CopiaTisTest extends TestCase
{
    use RefreshDatabase;

    private function cuenta(): FrioCuentaCorreo
    {
        return FrioCuentaCorreo::create([
            'nombre' => 'contacto tecnoinnsoft',
            'host' => 'smtp.hostinger.com',
            'puerto' => 465,
            'tope_diario' => 900,
            'jornada_inicio' => 8,
            'jornada_fin' => 16,
            'remitente_email' => 'contacto@tecnoinnsoft.com',
            'remitente_nombre' => 'Equipo Tis',
            'usuario' => 'contacto@tecnoinnsoft.com',
            'activa' => true,
        ]);
    }

    private function campania(): FrioCampania
    {
        return FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'diagnostico_url' => 'https://tecnoinnsoft.com/test-madurez-digital/',
            'tope_diario' => 900,
            'activa' => false,
            'cuenta_correo_id' => $this->cuenta()->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $contacto
     * @param  array<string, mixed>  $extra
     */
    private function suscriptor(FrioCampania $campania, array $contacto = [], array $extra = []): FrioSuscriptor
    {
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900111222-3',
            'nombre' => 'ACERO INDUSTRIAL S.A.S.',
            'estado' => 'Prospecto',
            'linea_negocio' => 'Tecnoinnsoft',
        ]);

        $registro = Contacto::create(array_merge([
            'entidad_id' => $entidad->id,
            'nombres' => 'Santiago',
            'apellidos' => 'Perez',
            'email_contacto' => 'sst@aceroindustrial.com',
            'estado' => 'Activo',
        ], $contacto));

        return FrioSuscriptor::create(array_merge([
            'campania_id' => $campania->id,
            'entidad_id' => $entidad->id,
            'contacto_id' => $registro->id,
            'tipo_destinatario' => 'institucional',
            'base_legal' => 'b2b_institucional',
            'autorizacion_estado' => FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
            'estado' => FrioSuscriptor::ESTADO_ACTIVO,
            'calificacion' => 47.5,
            'semaforo' => 'Critico',
            'banda' => 'critico',
        ], $extra));
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function paso(FrioCampania $campania, array $datos): FrioPaso
    {
        return FrioPaso::create($datos + [
            'campania_id' => $campania->id,
            'estado' => 'borrador',
            'activo' => false,
        ]);
    }

    #[Test]
    public function la_copia_real_no_deja_huecos_en_ninguno_de_los_cinco_pasos(): void
    {
        $campania = $this->campania();
        $suscriptor = $this->suscriptor($campania);
        $resolver = app(ResolverPlantillasService::class);

        foreach (CopiaCampanaTis::pasos() as $datos) {
            $paso = $this->paso($campania, $datos);
            $contenido = $resolver->resolver($paso, $suscriptor, $campania);

            // A message with a hole does not go out: if one of the five steps
            // has a hole, the sequence stops on its first day.
            $this->assertSame(
                [],
                $contenido['placeholders_vacios'],
                "El paso {$datos['orden']} tiene un hueco: ".implode(', ', $contenido['placeholders_vacios']),
            );

            $this->assertStringNotContainsString('{{', $contenido['asunto'].' '.$contenido['cuerpo']);
            $this->assertStringNotContainsString('()', $contenido['cuerpo'], "El paso {$datos['orden']} deja un parentesis vacio.");
        }
    }

    #[Test]
    public function sin_cuenta_remitente_la_copia_no_sale(): void
    {
        $campania = FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'tope_diario' => 900,
            'activa' => false,
        ]);

        $suscriptor = $this->suscriptor($campania);
        $paso = $this->paso($campania, [
            'orden' => 2,
            'tipo' => 'comercial',
            'espera_dias' => 2,
            'asunto' => 'Su autoevaluacion',
            'cuerpo' => 'Desde {{SENDER_NAME}} le escribimos.',
        ]);

        $contenido = app(ResolverPlantillasService::class)->resolver($paso, $suscriptor, $campania);

        // The sender is part of the message: without it the message says
        // "Desde  le escribimos" and that is a hole like any other.
        $this->assertContains('{{SENDER_NAME}}', $contenido['placeholders_vacios']);
    }

    #[Test]
    public function un_nombre_con_N_A_no_aparece_en_el_saludo(): void
    {
        $campania = $this->campania();
        $suscriptor = $this->suscriptor($campania, [
            'nombres' => 'Santiago N/A',
            'apellidos' => 'Perez Castaño',
        ]);

        $paso = $this->paso($campania, [
            'orden' => 2,
            'tipo' => 'comercial',
            'espera_dias' => 2,
            'asunto' => 'Su autoevaluacion',
            'cuerpo' => 'Cordial saludo, {{nombre}}:',
        ]);

        $contenido = app(ResolverPlantillasService::class)->resolver($paso, $suscriptor, $campania);

        // "N/A" is what the public register writes when there is no second
        // name, and "NATALIA URIBE CUARTAS" is how it writes the rest: the
        // salutation is neither.
        $this->assertSame('Cordial saludo, Santiago Perez Castaño:', $contenido['cuerpo']);
        $this->assertSame([], $contenido['placeholders_vacios']);
    }

    #[Test]
    public function sin_nombre_la_copia_saluda_a_la_empresa_y_no_a_sin_nombre(): void
    {
        $campania = $this->campania();
        $suscriptor = $this->suscriptor($campania, [
            'nombres' => 'Sin nombre',
            'apellidos' => '',
        ]);

        $paso = $this->paso($campania, [
            'orden' => 2,
            'tipo' => 'comercial',
            'espera_dias' => 2,
            'asunto' => 'Su autoevaluacion',
            'cuerpo' => 'Cordial saludo, {{nombre}}:',
        ]);

        $contenido = app(ResolverPlantillasService::class)->resolver($paso, $suscriptor, $campania);

        // The contact has no name, but the mailbox IS the company's: the
        // copy greets the company (never "Sin nombre") and it has no hole,
        // so the message goes out.
        //
        // Before this, the name came back empty, the copy had a hole and
        // the subscriber was left without its email of the day (that is
        // what happened to one lead of TIS-200 on 2026-12-09).
        $this->assertSame('Cordial saludo, Acero Industrial S.A.S.:', $contenido['cuerpo']);
        $this->assertSame([], $contenido['placeholders_vacios']);
    }

    #[Test]
    public function el_ultimo_paso_cuenta_las_veces_en_singular_y_en_plural(): void
    {
        $campania = $this->campania();
        $suscriptor = $this->suscriptor($campania);
        $resolver = app(ResolverPlantillasService::class);

        $paso = $this->paso($campania, [
            'orden' => 5,
            'tipo' => 'comercial',
            'espera_dias' => 9,
            'asunto' => 'Cierro el tema',
            'cuerpo' => 'Le escribi {{envios_texto}} porque su autoevaluacion lo dice.',
        ]);

        $this->assertStringContainsString(
            'Le escribi 5 veces',
            $resolver->resolver($paso, $suscriptor, $campania, 4)['cuerpo'],
        );

        $this->assertStringContainsString(
            'Le escribi una vez',
            $resolver->resolver($paso, $suscriptor, $campania, 0)['cuerpo'],
        );
    }

    #[Test]
    public function el_link_de_tracking_es_corto_y_resuelve(): void
    {
        $campania = $this->campania();
        $suscriptor = $this->suscriptor($campania);
        $tokens = app(TokenTrackingService::class);

        $url = $tokens->url($suscriptor, TokenTrackingService::TIPO_BAJA, 'tecnoinnsoft.com');

        // The link is the TEXT of the link in the body of the email: 400
        // characters of base64 do not fit in a line.
        $this->assertLessThan(80, strlen($url), 'El link no entra en una linea: '.$url);

        // Rendered twice, the same link: the token is created once.
        $this->assertSame($url, $tokens->url($suscriptor, TokenTrackingService::TIPO_BAJA, 'tecnoinnsoft.com'));

        $token = substr($url, strrpos($url, '/') + 1);
        $datos = $tokens->verificar($token);

        $this->assertNotNull($datos);
        $this->assertSame($suscriptor->id, $datos['suscriptor_id']);
        $this->assertSame(TokenTrackingService::TIPO_BAJA, $datos['tipo']);
        $this->assertNull($tokens->verificar('no-existe'));
    }

    #[Test]
    public function el_preview_muestra_las_dos_variantes_del_asunto(): void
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

        $campania = $this->campania();
        $suscriptor = $this->suscriptor($campania);

        $paso = $this->paso($campania, [
            'orden' => 2,
            'tipo' => 'comercial',
            'espera_dias' => 2,
            'asunto' => 'El {{calificacion}}% de su autoevaluacion',
            'asunto_b' => 'Sabe cuanto de su gestion esta en papel?',
            'cuerpo' => 'Su autoevaluacion dio {{calificacion}}%.',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$usuario->createToken('test-token')->plainTextToken)
            ->postJson('/api/v1/frio/pasos/'.$paso->id.'/preview', [
                'suscriptor_id' => $suscriptor->id,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.asunto_a', 'El 47,5% de su autoevaluacion')
            ->assertJsonPath('data.asunto_b', 'Sabe cuanto de su gestion esta en papel?')
            ->assertJsonPath('data.placeholders_vacios', []);

        // The chosen one is the one that goes out: a critical company gets A.
        $response->assertJsonPath('data.variante', 'a')
            ->assertJsonPath('data.asunto', 'El 47,5% de su autoevaluacion');
    }
}
