<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioPaso;
use App\Frio\Services\CopiaCampanaTisVariante;
use App\Frio\Services\ResolverPlantillasService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The FIRST ask of the campaign: ONE WORD.
 *
 * The copy promised "una palabra" and the button opened a form of 31
 * steps (twenty minutes): 306 people opened the mail and ONE clicked. The
 * promise and the button have to say the same thing.
 *
 * The button opens the mail client with the subject ready and the answer
 * lands in the manual mailbox (the "Responder a"), where a person reads
 * it and places it as a label (Captar, Contestar, Seguimiento o
 * Presupuestos). It is not a link the site can measure: the word is the
 * signal.
 */
class CopiaPalabraTest extends TestCase
{
    use RefreshDatabase;

    private function campania(): FrioCampania
    {
        return FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'tope_diario' => 900,
            'activa' => false,
        ]);
    }

    /**
     * The first step asks for a word and does NOT send the person to the
     * twenty-minute form.
     */
    #[Test]
    public function el_primer_correo_pide_una_palabra_y_no_manda_al_formulario(): void
    {
        $pasos = CopiaCampanaTisVariante::pasos();

        $primer = collect($pasos)->firstWhere('orden', 2);

        $this->assertNotNull($primer, 'La variante tiene un primer paso');
        $this->assertStringContainsString('{{CONTESTAR_LINK}}', $primer['cuerpo'], 'El cuerpo pide la palabra');
        $this->assertStringNotContainsString(
            'veinte minutos: {{DIAGNOSTICO_LINK}}',
            $primer['cuerpo'],
            'El primer correo no manda al formulario de veinte minutos'
        );
        $this->assertSame('{{CONTESTAR_LINK}}', $primer['cta_url'], 'El boton abre el correo');
        $this->assertSame('Contestar con una palabra', $primer['cta_etiqueta'], 'El boton lo dice');
    }

    /**
     * The placeholder becomes a mailto to the mailbox that a person reads.
     */
    #[Test]
    public function el_boton_abre_el_correo_con_el_asunto_listo(): void
    {
        $campania = $this->campania();

        $cuenta = \App\Frio\Models\FrioCuentaCorreo::create([
            'nombre' => 'contacto tecnoinnsoft',
            'host' => 'smtp.hostinger.com',
            'puerto' => 465,
            'usuario' => 'contacto@tecnoinnsoft.com',
            'remitente_email' => 'contacto1@tecnoinnsoft.com',
            'remitente_nombre' => 'Tecnoinnsoft',
            'reply_to' => 'contacto@tecnoinnsoft.com',
            'activa' => true,
            'tope_diario' => 100,
            'jornada_inicio' => 7,
            'jornada_inicio_min' => 30,
            'jornada_fin' => 16,
        ]);

        // The account of the campaign: the resolver reads it from there.
        $campania->cuenta_correo_id = $cuenta->id;
        $campania->save();

        $paso = FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 2,
            'tipo' => 'comercial',
            'espera_dias' => 0,
            'asunto' => 'Le cuento un caso',
            'cuerpo' => 'Responda con una sola palabra: {{CONTESTAR_LINK}}',
            'cta_etiqueta' => 'Contestar con una palabra',
            'cta_url' => '{{CONTESTAR_LINK}}',
            'estado' => 'aprobado',
        ]);

        $entidad = \App\Models\Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900777888-9',
            'nombre' => 'EMPRESA DE PRUEBA',
            'estado' => 'Prospecto',
            'linea_negocio' => 'Tecnoinnsoft',
        ]);

        $contacto = \Modules\CRM\Models\Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Ana',
            'apellidos' => 'Restrepo',
            'email_contacto' => 'prueba@ejemplo.com',
            'estado' => 'Activo',
        ]);

        $suscriptor = \App\Frio\Models\FrioSuscriptor::create([
            'campania_id' => $campania->id,
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'estado' => \App\Frio\Models\FrioSuscriptor::ESTADO_ACTIVO,
            'tipo_destinatario' => 'institucional',
            'base_legal' => 'b2b_institucional',
            'autorizacion_estado' => \App\Frio\Models\FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
            'proximo_paso_id' => $paso->id,
        ]);

        $resuelto = app(ResolverPlantillasService::class)->resolver(
            $paso,
            $suscriptor,
            $campania,
        );

        $this->assertStringContainsString('mailto:contacto@tecnoinnsoft.com', $resuelto['cuerpo']);
        $this->assertStringContainsString('subject=Contestar', $resuelto['cuerpo']);
        $this->assertStringNotContainsString('{{', $resuelto['cuerpo'], 'No queda ningun placeholder sin resolver');
    }
}
