<?php

namespace Tests\Unit\Application\Services;

use App\Application\Services\DigitoVerificacionNit;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * El digito de verificacion del NIT.
 *
 * Una app que compara por NIT solo funciona si el numero que trae el
 * CRM tiene la misma forma que el de la app (9 digitos + verificador).
 */
class DigitoVerificacionNitTest extends TestCase
{
    #[Test]
    public function el_digito_de_verificacion_se_calcula_con_los_pesos_de_la_dian(): void
    {
        // Los dos valores de campo (la casa y AVAL).
        $this->assertSame('0', DigitoVerificacionNit::calcular('900935453'));
        $this->assertSame('8', DigitoVerificacionNit::calcular('901940570'));
        $this->assertSame('4', DigitoVerificacionNit::calcular('901222067'));
    }

    #[Test]
    public function el_nit_completo_le_agrega_el_digito(): void
    {
        $this->assertSame('9019405708', DigitoVerificacionNit::nitCompleto('901940570'));
        $this->assertSame('9009354530', DigitoVerificacionNit::calcular('900935453') === '0' ? '9009354530' : null);
    }

    #[Test]
    public function un_nit_que_ya_trae_el_digito_se_normaliza(): void
    {
        $this->assertSame('9009354530', DigitoVerificacionNit::nitCompleto('900935453-0'));
        $this->assertSame('9009354530', DigitoVerificacionNit::nitCompleto('9009354530'));
    }

    #[Test]
    public function un_nit_con_el_digito_mal_puesto_no_se_inventa(): void
    {
        // El ultimo digito no es el verificador: no se toca nada.
        $this->assertNull(DigitoVerificacionNit::nitCompleto('9009354531'));
    }

    #[Test]
    public function lo_que_no_es_un_nit_de_sociedad_no_se_calcula(): void
    {
        // Una cedula (8 digitos) es de persona natural: otra regla, no se
        // adivina.
        $this->assertNull(DigitoVerificacionNit::calcular('12345678'));
        $this->assertNull(DigitoVerificacionNit::nitCompleto('12345678'));
        $this->assertNull(DigitoVerificacionNit::nitCompleto(''));
        $this->assertNull(DigitoVerificacionNit::nitCompleto('ACME S.A.S'));
    }
}
