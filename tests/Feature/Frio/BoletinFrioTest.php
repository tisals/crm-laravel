<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\BoletinService;
use App\Frio\Services\ResolverPlantillasService;
use App\Frio\Services\TokenTrackingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The bulletin.
 *
 * The closing email of the sequence does not close the door: it offers the
 * bulletin, and the click on that link is the CONSENT (the same way the
 * permission link is). What the click does:
 *
 *   1. it authorizes the subscriber of the cold campaign (the footer of
 *      every message says "y, si usted lo autoriza, comunicaciones sobre el
 *      diagnostico digital": nobody can be added to a list without asking);
 *   2. it adds the contact to the BULLETIN campaign, which is a campaign of
 *      this same engine: it has its own quota, its own unsubscribe and its
 *      own tracking.
 *
 * Without this, the last email would promise a newsletter that nobody sends
 * to anybody: 47 companies waiting for a mail that never arrives.
 */
class BoletinFrioTest extends TestCase
{
    use RefreshDatabase;

    private FrioCuentaCorreo $cuenta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cuenta = FrioCuentaCorreo::create([
            'nombre' => 'contacto tecnoinnsoft',
            'host' => 'smtp.hostinger.com',
            'puerto' => 465,
            'usuario' => 'contacto@tecnoinnsoft.com',
            'clave_cifrada' => 'x',
            'remitente_email' => 'contacto@tecnoinnsoft.com',
            'remitente_nombre' => 'Equipo TIS',
            'activa' => true,
            'tope_diario' => 900,
            'jornada_inicio' => 7,
            'jornada_inicio_min' => 30,
            'jornada_fin' => 16,
        ]);
    }

    private function campana(string $codigo, string $diagnostico = 'https://tecnoinnsoft.com/test-madurez-digital/'): FrioCampania
    {
        $campania = FrioCampania::create([
            'nombre' => $codigo,
            'codigo' => $codigo,
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'tope_diario' => 900,
            'activa' => true,
            'cuenta_correo_id' => $this->cuenta->id,
            'diagnostico_url' => $diagnostico,
            // Donde aterriza la persona que se apunta al boletin.
            'boletin_url' => 'https://tecnoinnsoft.com/blog/',
        ]);

        FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 1,
            'tipo' => FrioPaso::TIPO_COMERCIAL,
            'espera_dias' => 0,
            'asunto' => 'Hola',
            'cuerpo' => 'Cuerpo.',
            'estado' => FrioPaso::ESTADO_APROBADO,
            'activo' => true,
        ]);

        return $campania;
    }

    private function suscriptor(FrioCampania $campania, string $email): FrioSuscriptor
    {
        $entidad = \App\Models\Entidad::create([
            'tipo_persona' => 'Juridica',
            'nombre' => 'EMPRESA '.uniqid(),
            'estado' => 'Prospecto',
        ]);

        $contacto = \App\Models\Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Ana',
            'apellidos' => 'Ruiz',
            'email_contacto' => $email,
            'estado' => 'Activo',
        ]);

        return FrioSuscriptor::create([
            'campania_id' => $campania->id,
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'tipo_destinatario' => 'institucional',
            'base_legal' => 'b2b_institucional',
            'autorizacion_estado' => FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
            'estado' => FrioSuscriptor::ESTADO_ACTIVO,
            'proximo_envio_at' => now()->subMinute(),
        ]);
    }

    #[Test]
    public function el_clic_en_el_boletin_apunta_a_la_campana_del_boletin(): void
    {
        // The bulletin campaign is created by its own command.
        $this->artisan('crm:boletin-seed')->assertSuccessful();

        $fria = $this->campana('TIS-PILOTO');
        $suscriptor = $this->suscriptor($fria, 'interesada@empresa.com');

        // The token of the bulletin link, the same way the copy uses it.
        $token = app(TokenTrackingService::class)
            ->url($suscriptor, TokenTrackingService::TIPO_BOLETIN, 'tecnoinnsoft.com');

        $this->assertStringContainsString('/api/v1/frio/tracking/', $token);

        $r = $this->getJson('/api/v1/frio/tracking/'.basename($token));

        $r->assertOk();

        // The consent is recorded: the footer of every message says that
        // further communications need it.
        $suscriptor->refresh();

        $this->assertSame(
            FrioSuscriptor::AUTORIZACION_AUTORIZADO,
            $suscriptor->autorizacion_estado,
            'El clic es la autorizacion: sin ella no se puede seguir escribiendo.',
        );

        // And the contact is on the bulletin list: a subscriber of the
        // bulletin campaign, with its first digest pending.
        $boletin = FrioCampania::where('codigo', BoletinService::CODIGO)->first();

        $this->assertNotNull($boletin, 'La campana del boletin tiene que existir.');

        $apuntado = FrioSuscriptor::where('campania_id', $boletin->id)
            ->where('contacto_id', $suscriptor->contacto_id)
            ->first();

        $this->assertNotNull($apuntado, 'El clic tiene que apuntar al boletin.');
        $this->assertSame(FrioSuscriptor::AUTORIZACION_AUTORIZADO, $apuntado->autorizacion_estado);
        $this->assertNotNull($apuntado->proximo_envio_at, 'El digest le espera.');
    }

    #[Test]
    public function el_clic_en_el_boletin_no_apunta_dos_veces(): void
    {
        $this->artisan('crm:boletin-seed')->assertSuccessful();

        $fria = $this->campana('TIS-PILOTO');
        $suscriptor = $this->suscriptor($fria, 'interesada@empresa.com');

        $token = app(TokenTrackingService::class)
            ->url($suscriptor, TokenTrackingService::TIPO_BOLETIN, 'tecnoinnsoft.com');

        $this->getJson('/api/v1/frio/tracking/'.basename($token))->assertOk();
        $this->getJson('/api/v1/frio/tracking/'.basename($token))->assertOk();

        $boletin = FrioCampania::where('codigo', BoletinService::CODIGO)->first();

        $this->assertSame(
            1,
            FrioSuscriptor::where('campania_id', $boletin->id)
                ->where('contacto_id', $suscriptor->contacto_id)
                ->count(),
            'Un clic de mas no puede duplicar a nadie en la lista.',
        );
    }

    #[Test]
    public function la_campana_del_boletin_tiene_sus_digests_semanales(): void
    {
        $this->artisan('crm:boletin-seed')->assertSuccessful();

        $boletin = FrioCampania::where('codigo', BoletinService::CODIGO)->first();

        $this->assertNotNull($boletin);
        $this->assertTrue((bool) $boletin->activa, 'El boletin se envia solo.');

        $pasos = FrioPaso::where('campania_id', $boletin->id)->orderBy('orden')->get();

        $this->assertGreaterThanOrEqual(4, $pasos->count(), 'El boletin tiene digests, no uno solo.');

        // The first one goes out right away; the others are a week apart.
        $this->assertSame(0, (int) $pasos->first()->espera_dias);

        foreach ($pasos->skip(1) as $paso) {
            $this->assertSame(7, (int) $paso->espera_dias, 'Un digest por semana.');
        }
    }

    #[Test]
    public function los_links_apuntan_a_la_url_publica_del_tracking(): void
    {
        // El sitio de la marca NO tiene la ruta del tracking: los links
        // apuntaban ahi y daban 404 (la campana no midio ni una apertura,
        // ni un clic, ni una baja).
        config(['frio.tracking_base' => 'https://mercury.tecnoinnsoft.com/api/v1/frio/tracking']);

        $fria = $this->campana('TIS-PILOTO');
        $suscriptor = $this->suscriptor($fria, 'interesada@empresa.com');

        $tokens = app(TokenTrackingService::class);

        $clic = $tokens->url($suscriptor, TokenTrackingService::TIPO_BOLETIN, 'tecnoinnsoft.com');
        $pixel = $tokens->url($suscriptor, TokenTrackingService::TIPO_APERTURA, 'tecnoinnsoft.com');

        $this->assertStringStartsWith('https://mercury.tecnoinnsoft.com/api/v1/frio/tracking/', $clic);
        $this->assertStringStartsWith('https://mercury.tecnoinnsoft.com/api/v1/frio/tracking/', $pixel);
        $this->assertStringEndsWith('.gif', $pixel);
    }

    #[Test]
    public function un_navegador_que_hace_clic_aterriza_en_la_pagina(): void
    {
        config(['frio.tracking_base' => 'https://mercury.tecnoinnsoft.com/api/v1/frio/tracking']);

        $this->artisan('crm:boletin-seed')->assertSuccessful();

        $fria = $this->campana('TIS-PILOTO');
        $suscriptor = $this->suscriptor($fria, 'interesada@empresa.com');

        $token = app(TokenTrackingService::class)
            ->url($suscriptor, TokenTrackingService::TIPO_BOLETIN, 'tecnoinnsoft.com');

        // Una persona: el enlace tiene que llevarla a la pagina, no a un
        // JSON. El sitio, en cambio, sigue recibiendo el JSON.
        $this->get('/api/v1/frio/tracking/'.basename($token), [
            'Accept' => 'text/html,application/xhtml+xml',
        ])->assertRedirect();

        $this->getJson('/api/v1/frio/tracking/'.basename($token))
            ->assertOk()
            ->assertJson(['ok' => true]);
    }

    #[Test]
    public function la_baja_le_responde_a_la_persona_una_confirmacion(): void
    {
        config(['frio.tracking_base' => 'https://mercury.tecnoinnsoft.com/api/v1/frio/tracking']);

        $fria = $this->campana('TIS-PILOTO');
        $suscriptor = $this->suscriptor($fria, 'interesada@empresa.com');

        $token = app(TokenTrackingService::class)
            ->url($suscriptor, TokenTrackingService::TIPO_BAJA, 'tecnoinnsoft.com');

        $r = $this->get('/api/v1/frio/tracking/'.basename($token), [
            'Accept' => 'text/html',
        ]);

        $r->assertOk();
        $r->assertSee('No le escribimos mas', false);
    }

    #[Test]
    public function el_cta_de_un_paso_resuelve_el_link_del_boletin_y_no_el_placeholder(): void
    {
        // El CTA del ultimo paso es el enlace del boletin. Si el destino
        // no lo resuelve, la persona aterriza en un "{{BOLETIN_LINK}}"
        // literal (una url que no existe).
        config(['frio.tracking_base' => 'https://mercury.tecnoinnsoft.com/api/v1/frio/tracking']);

        $this->artisan('crm:boletin-seed')->assertSuccessful();

        $fria = $this->campana('TIS-PILOTO');
        $suscriptor = $this->suscriptor($fria, 'interesada@empresa.com');

        $paso = FrioPaso::where('campania_id', $fria->id)->orderBy('orden')->first();
        $paso->cta_url = '{{BOLETIN_LINK}}';
        $paso->save();

        // El token del clic lleva el paso que el motor le mando al
        // suscriptor (`proximo_paso_id`): sin el, el clic no sabe que CTA
        // resolver y cae al diagnostico de la campana.
        $suscriptor->proximo_paso_id = $paso->id;
        $suscriptor->save();

        $token = app(TokenTrackingService::class)
            ->url($suscriptor, TokenTrackingService::TIPO_CLIC, 'tecnoinnsoft.com');

        $r = $this->getJson('/api/v1/frio/tracking/'.basename($token));

        $r->assertOk();

        $destino = (string) $r->json('destino');

        $this->assertStringNotContainsString('{{', $destino, 'El destino no puede ser un placeholder.');
        $this->assertStringContainsString('/api/v1/frio/tracking/', $destino);
    }

    #[Test]
    public function la_copia_del_ultimo_correo_puede_ofrecer_el_boletin(): void
    {
        $this->artisan('crm:boletin-seed')->assertSuccessful();

        $fria = $this->campana('TIS-PILOTO');
        $suscriptor = $this->suscriptor($fria, 'interesada@empresa.com');

        $paso = FrioPaso::where('campania_id', $fria->id)->first();
        $paso->cuerpo = 'QUIERO EL BOLETIN: {{BOLETIN_LINK}}';
        $paso->save();

        $contenido = app(ResolverPlantillasService::class)->resolver($paso, $suscriptor, $fria);

        $this->assertStringNotContainsString('{{BOLETIN_LINK}}', $contenido['cuerpo']);
        $this->assertStringContainsString('/api/v1/frio/tracking/', $contenido['cuerpo']);
    }
}
