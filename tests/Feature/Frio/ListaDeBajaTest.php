<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\TokenTrackingService;
use App\Mail\ComunicadoFrioMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Transport\ArrayTransport;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The unsubscribe that the MAIL CLIENT does by itself.
 *
 * The footer of every message offers a link to leave the list, but a
 * person who never wants to hear from us again should not have to find
 * it. Gmail and Outlook show a native "Unsubscribe" button that works
 * WITHOUT opening the message: the client sends a POST to the address
 * that the message declares in `List-Unsubscribe`.
 *
 * Google requires that button for anyone who sends in volume, and it is
 * also the honest thing to do: leaving the list takes one click, and
 * the complaint (which damages the domain) never arrives.
 *
 * The address is the SAME one the person clicks in the body: one
 * endpoint, two ways in (a GET for the person, a POST for the client).
 */
class ListaDeBajaTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function el_correo_declara_la_baja_y_el_one_click(): void
    {
        $transport = new ArrayTransport();
        $mailer = new Mailer('array', app('view'), $transport);

        $url = 'https://mercury.tecnoinnsoft.com/api/v1/frio/tracking/abc123';

        $mailer->send(new ComunicadoFrioMail(
            'El asunto',
            'El cuerpo',
            'sst@acero.com',
            'contacto1@tecnoinnsoft.com',
            'Tecnoinnsoft',
            null,
            'contacto@tecnoinnsoft.com',
            $url,
        ));

        $cabeceras = $transport->messages()->first()->getOriginalMessage()->getHeaders();

        $baja = $cabeceras->get('List-Unsubscribe');

        $this->assertNotNull($baja, 'El correo tiene que declarar la lista de baja.');
        $this->assertSame('<'.$url.'>', $baja->getBodyAsString(), 'La cabecera va entre corchetes angulares.');

        $oneClick = $cabeceras->get('List-Unsubscribe-Post');

        $this->assertNotNull($oneClick, 'Sin esta cabecera el boton de baja del cliente no hace nada.');
        $this->assertSame('List-Unsubscribe=One-Click', $oneClick->getBodyAsString());
    }

    #[Test]
    public function el_one_click_da_de_alta_la_baja(): void
    {
        config(['frio.tracking_base' => 'https://mercury.tecnoinnsoft.com/api/v1/frio/tracking']);

        $suscriptor = $this->suscriptor();

        $token = app(TokenTrackingService::class)
            ->url($suscriptor, TokenTrackingService::TIPO_BAJA, 'tecnoinnsoft.com');

        // El cliente de correo manda un POST con este cuerpo. No es una
        // persona: espera un 200, no una pagina ni una redireccion.
        $r = $this->post('/api/v1/frio/tracking/'.basename($token), [
            'List-Unsubscribe' => 'One-Click',
        ]);

        $r->assertOk();
        $this->assertFalse($r->isRedirect(), 'El cliente de correo no sigue redirecciones.');

        $this->assertSame(
            FrioSuscriptor::ESTADO_SUPRIMIDO,
            $suscriptor->fresh()->estado,
            'La baja tiene que ser inmediata y definitiva.',
        );

        $this->assertSame(
            1,
            FrioEvento::where('evento', FrioEvento::BAJA)->count(),
            'Una baja se cuenta como baja, no como clic: el panel cuenta los dos por separado.',
        );

        $this->assertSame(
            0,
            FrioEvento::where('evento', FrioEvento::CLIC)->count(),
            'La baja no puede inflar el numero de clics de la campana.',
        );
    }

    #[Test]
    public function el_post_sin_token_no_da_de_alta_nada(): void
    {
        $this->post('/api/v1/frio/tracking/token-que-no-existe', [
            'List-Unsubscribe' => 'One-Click',
        ])->assertNotFound();
    }

    private function suscriptor(): FrioSuscriptor
    {
        $entidad = \App\Models\Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900555444-1',
            'nombre' => 'ACERO S.A.S.',
            'estado' => 'Prospecto',
            'linea_negocio' => 'Tecnoinnsoft',
        ]);

        $contacto = \Modules\CRM\Models\Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Ana',
            'apellidos' => 'Restrepo',
            'email_contacto' => 'sst@acero.com',
            'estado' => 'Activo',
        ]);

        $campania = FrioCampania::create([
            'nombre' => 'TIS - Diagnostico digital SG-SST',
            'codigo' => 'TIS-LISTA',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'objetivo' => 'Que la empresa se registre al diagnostico.',
            'tope_diario' => 900,
            'activa' => false,
        ]);

        $paso = FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 2,
            'tipo' => 'comercial',
            'espera_dias' => 0,
            'asunto' => 'Le cuento un caso',
            'cuerpo' => 'El cuerpo.',
            'estado' => 'aprobado',
        ]);

        return FrioSuscriptor::create([
            'campania_id' => $campania->id,
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'estado' => FrioSuscriptor::ESTADO_ACTIVO,
            'tipo_destinatario' => 'institucional',
            'base_legal' => 'b2b_institucional',
            'autorizacion_estado' => FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
            'proximo_paso_id' => $paso->id,
        ]);
    }
}
