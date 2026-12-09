<?php

namespace Tests\Unit\Frio;

use App\Frio\Services\ClasificarDestinatarioService;
use PHPUnit\Framework\TestCase;

/**
 * The legal basis of a cold contact.
 *
 * These are the rules the SIC's doctrine draws: the institutional channels
 * of a company are B2B and can be contacted for commercial purposes; the
 * personal data of a natural person needs the owner's prior authorization,
 * and the first contact may only be informative.
 */
class ClasificarDestinatarioServiceTest extends TestCase
{
    private ClasificarDestinatarioService $clasificador;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clasificador = new ClasificarDestinatarioService();
    }

    public function test_un_buzon_funcional_es_institucional_y_no_requiere_autorizacion(): void
    {
        $resultado = $this->clasificador->clasificar('info@ecobugcontroldeplagas.com', '', 'ECOBUG CONTROL DE PLAGAS');

        $this->assertSame(ClasificarDestinatarioService::TIPO_INSTITUCIONAL, $resultado['tipo_destinatario']);
        $this->assertSame(ClasificarDestinatarioService::BASE_B2B, $resultado['base_legal']);
        $this->assertSame(ClasificarDestinatarioService::AUTORIZACION_NO_REQUERIDA, $resultado['autorizacion_estado']);
    }

    public function test_el_dominio_propio_de_la_empresa_es_institucional(): void
    {
        $resultado = $this->clasificador->clasificar('sst@tecnoinnsoft.com', '', 'TECNOINNSOFT', 'tecnoinnsoft.com');

        $this->assertSame(ClasificarDestinatarioService::TIPO_INSTITUCIONAL, $resultado['tipo_destinatario']);
        $this->assertSame(ClasificarDestinatarioService::AUTORIZACION_NO_REQUERIDA, $resultado['autorizacion_estado']);
    }

    public function test_un_buzon_de_la_empresa_en_un_dominio_gratuito_sigue_siendo_institucional(): void
    {
        // "secretariaasadero@" for "ASADEROS EL LLANERAZO": the mailbox is
        // the company's, even on a free provider.
        $resultado = $this->clasificador->clasificar('secretariaasadero@gmail.com', 'Jonathan Armando Mendez Osorio', 'Asaderos el llanerazo mo');

        $this->assertSame(ClasificarDestinatarioService::TIPO_INSTITUCIONAL, $resultado['tipo_destinatario']);
        $this->assertSame(ClasificarDestinatarioService::AUTORIZACION_NO_REQUERIDA, $resultado['autorizacion_estado']);
    }

    public function test_el_correo_de_una_persona_natural_requiere_autorizacion(): void
    {
        $resultado = $this->clasificador->clasificar('juan.garcia@gmail.com', 'Juan Garcia Lopez', 'MI EMPRESA S.A.S.');

        $this->assertSame(ClasificarDestinatarioService::TIPO_PERSONA_NATURAL, $resultado['tipo_destinatario']);
        $this->assertSame(ClasificarDestinatarioService::BASE_REGISTRO_PUBLICO, $resultado['base_legal']);
        $this->assertSame(ClasificarDestinatarioService::AUTORIZACION_PENDIENTE, $resultado['autorizacion_estado']);
    }

    public function test_un_dominio_gratuito_con_formato_personal_se_trata_como_persona_natural(): void
    {
        $resultado = $this->clasificador->clasificar('nmontano1205@gmail.com', 'Yesenia Montaño Jordan', 'MI EMPRESA S.A.S.');

        $this->assertSame(ClasificarDestinatarioService::TIPO_PERSONA_NATURAL, $resultado['tipo_destinatario']);
        $this->assertSame(ClasificarDestinatarioService::AUTORIZACION_PENDIENTE, $resultado['autorizacion_estado']);
    }

    public function test_un_contacto_previo_no_necesita_una_nueva_autorizacion(): void
    {
        $resultado = $this->clasificador->clasificar('info@deseguridad.net', 'Laura Perez', 'DESEGURIDAD NET', 'deseguridad.net', true);

        $this->assertSame(ClasificarDestinatarioService::BASE_RELACION_PREVIA, $resultado['base_legal']);
        $this->assertSame(ClasificarDestinatarioService::AUTORIZACION_NO_REQUERIDA, $resultado['autorizacion_estado']);
    }

    public function test_una_entidad_que_es_una_persona_natural_es_siempre_dato_personal(): void
    {
        // The row is a person registered as an employer: the mailbox looks
        // like a company channel, but it is the person's data.
        $resultado = $this->clasificador->clasificar(
            'nmontano1205@gmail.com',
            'Yesenia Montaño Jordan',
            'YESENIA MONTAÑO JORDAN',
            null,
            false,
            true
        );

        $this->assertSame(ClasificarDestinatarioService::TIPO_PERSONA_NATURAL, $resultado['tipo_destinatario']);
        $this->assertSame(ClasificarDestinatarioService::AUTORIZACION_PENDIENTE, $resultado['autorizacion_estado']);
    }

    public function test_el_motivo_siempre_explica_la_clasificacion(): void
    {
        $resultado = $this->clasificador->clasificar('info@ecobug.com', '', 'ECOBUG');

        $this->assertNotEmpty($resultado['motivo']);
    }

    public function test_una_empresa_con_relacion_previa_sigue_siendo_institucional(): void
    {
        // The bug that broke the campaign report (2026-11-28): every known
        // contact was stamped "persona_natural" only because it already
        // lived in the CRM. A company is a company.
        $resultado = $this->clasificador->clasificar(
            'info@deseguridad.net',
            'Laura Perez',
            'DESEGURIDAD NET',
            'deseguridad.net',
            true,
            false
        );

        $this->assertSame(ClasificarDestinatarioService::TIPO_INSTITUCIONAL, $resultado['tipo_destinatario']);
        $this->assertSame(ClasificarDestinatarioService::BASE_RELACION_PREVIA, $resultado['base_legal']);
        $this->assertSame(ClasificarDestinatarioService::AUTORIZACION_NO_REQUERIDA, $resultado['autorizacion_estado']);
    }

    public function test_una_persona_natural_con_relacion_previa_sigue_siendo_persona_natural(): void
    {
        $resultado = $this->clasificador->clasificar(
            'laura.perez@gmail.com',
            'Laura Perez',
            'LAURA PEREZ',
            null,
            true,
            true
        );

        $this->assertSame(ClasificarDestinatarioService::TIPO_PERSONA_NATURAL, $resultado['tipo_destinatario']);
        $this->assertSame(ClasificarDestinatarioService::BASE_RELACION_PREVIA, $resultado['base_legal']);
        $this->assertSame(ClasificarDestinatarioService::AUTORIZACION_NO_REQUERIDA, $resultado['autorizacion_estado']);
    }
}
