<?php

namespace Tests\Unit\Frio;

use App\Frio\Services\VerificarTamanoService;
use PHPUnit\Framework\TestCase;

/**
 * The size band, read from the public record and crossed with the risk.
 *
 * The number of standards alone does not tell the size: the SG-SST applies
 * the same 60 standards to a company of more than 50 workers with risk
 * class III and to a company of 10 workers with risk class V.
 */
class VerificarTamanoServiceTest extends TestCase
{
    private VerificarTamanoService $servicio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->servicio = new VerificarTamanoService();
    }

    public function test_riesgo_bajo_distingue_las_bandas_por_el_conteo_de_estandares(): void
    {
        // Riesgo I (1), II (2) y III (3): el set reducido.
        $this->assertSame('hasta_10', $this->servicio->banda(10, 1));
        $this->assertSame('hasta_50', $this->servicio->banda(21, 1));
        $this->assertSame('hasta_50', $this->servicio->banda(21, 2));
        $this->assertSame('hasta_50', $this->servicio->banda(21, 3));
        $this->assertSame('mayor_50', $this->servicio->banda(60, 3));
    }

    public function test_riesgo_alto_no_permite_leer_el_tamano(): void
    {
        // 60 estandares: mas de 50 trabajadores con riesgo III, o cualquier
        // tamano con riesgo IV o V. Sin cruce, no se sabe el tamano.
        $this->assertSame('desconocido', $this->servicio->banda(60, 4));
        $this->assertSame('desconocido', $this->servicio->banda(60, 5));
    }

    public function test_sin_riesgo_o_sin_estandares_no_hay_banda(): void
    {
        $this->assertSame('desconocido', $this->servicio->banda(21, null));
        $this->assertSame('desconocido', $this->servicio->banda(null, 1));
        $this->assertSame('desconocido', $this->servicio->banda(null, null));
    }

    public function test_el_filtro_excluye_solo_las_bandas_conocidas(): void
    {
        $admitidas = ['hasta_10', 'hasta_50'];

        $this->assertTrue($this->servicio->cumpleCriterio('hasta_10', $admitidas));
        $this->assertTrue($this->servicio->cumpleCriterio('hasta_50', $admitidas));
        $this->assertFalse($this->servicio->cumpleCriterio('mayor_50', $admitidas));

        // Lo que no se puede saber no se descarta: se cuenta.
        $this->assertTrue($this->servicio->cumpleCriterio('desconocido', $admitidas));
        $this->assertTrue($this->servicio->cumpleCriterio(null, $admitidas));
    }

    public function test_cuenta_los_estandares_de_la_pagina(): void
    {
        $html = '<div>1. Recursos (10%) Estándar 1.1. Recursos financieros</div>'
            .'<div>Estándar 1.2. Recursos técnicos</div>'
            .'<p>Estándar 2.1. Selección</p>';

        $this->assertSame(3, $this->servicio->contarEstandares($html));
        $this->assertNull($this->servicio->contarEstandares(''));
        $this->assertNull($this->servicio->contarEstandares('<html>sin estándares</html>'));
    }
}
