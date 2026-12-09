<?php

namespace Tests\Unit\Frio;

use App\Frio\Services\LectorBaseSgSstService;
use PHPUnit\Framework\TestCase;

/**
 * The reading of the SG-SST base.
 */
class LectorBaseSgSstServiceTest extends TestCase
{
    private string $archivo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->archivo = tempnam(sys_get_temp_dir(), 'sgrl').'.csv';

        $contenido = "\xEF\xBB\xBFsemaforo-estado;Nombre;Nit;Fecha reporte;Calificacion;url;Nombres Rep legal;Apellidos Rep legal;Correo;TEl;Movil;TIpo ID;Numero ID;Estandares;Incumplidos\n"
            ."Crítico;FELIPE ZAPATA GALLEGO;1000188925;13/03/2026;47,5;https://sgrl.mintrabajo.gov.co/x;FELIPE N/A;ZAPATA GALLEGO;soltecenergyadmon@gmail.com;N/A;3009700964;Cédula;1000188925;;\n"
            ."Moderad...;Asaderos el llanerazo mo;100032204;21/07/2026;70,25;https://sgrl.mintrabajo.gov.co/y;JONATHAN;MENDEZ OSORIO;secretariaasadero@gmail.com;123;3001234567;N/A;123456;;\n"
            ."Moderad...;Alcaldia de Pupiales;899999999;01/01/2026;80;https://sgrl.mintrabajo.gov.co/z;JOSE;PEREZ;alcaldia@pupiales_narino.gov.co;N/A;300999;;N/A;;\n"
            ."Moderad...;Sin Correo;100055555;01/01/2026;80;https://sgrl.mintrabajo.gov.co/w;JOSE;PEREZ;N/A;N/A;300555;;N/A;;\n";

        file_put_contents($this->archivo, $contenido);
    }

    protected function tearDown(): void
    {
        if (is_file($this->archivo)) {
            unlink($this->archivo);
        }

        parent::tearDown();
    }

    public function test_lee_las_filas_validas_y_descarta_las_que_no_tienen_correo(): void
    {
        $lector = new LectorBaseSgSstService();
        $filas = iterator_to_array($lector->leer($this->archivo));

        $this->assertCount(3, $filas);
        $this->assertSame('1000188925', $filas[0]['nit']);
        $this->assertSame('FELIPE ZAPATA GALLEGO', $filas[0]['nombre']);
        $this->assertSame('soltecenergyadmon@gmail.com', $filas[0]['correo']);
        $this->assertSame('3009700964', $filas[0]['movil']);
    }

    public function test_el_bom_y_el_orden_de_las_columnas_no_importan(): void
    {
        $lector = new LectorBaseSgSstService();
        $filas = iterator_to_array($lector->leer($this->archivo));

        // The last row of the fixture has the N/A in the email: it is out.
        $this->assertSame('Asaderos el llanerazo mo', $filas[1]['nombre']);
    }

    public function test_califica_el_correo_con_comas_y_puntos(): void
    {
        $lector = new LectorBaseSgSstService();
        $filas = iterator_to_array($lector->leer($this->archivo));

        $this->assertSame('alcaldia@pupiales_narino.gov.co', $filas[2]['correo']);
    }

    public function test_calcula_la_banda_desde_la_calificacion(): void
    {
        $lector = new LectorBaseSgSstService();

        $this->assertSame(LectorBaseSgSstService::BANDA_CRITICO, $lector->banda('47,5'));
        $this->assertSame(LectorBaseSgSstService::BANDA_MODERADO, $lector->banda('70,25'));
        $this->assertSame(LectorBaseSgSstService::BANDA_ACEPTABLE, $lector->banda('80'));
        $this->assertSame(LectorBaseSgSstService::BANDA_ACEPTABLE, $lector->banda('84,5'));
    }

    public function test_distingue_una_persona_natural_de_una_empresa(): void
    {
        $lector = new LectorBaseSgSstService();

        $this->assertTrue($lector->esPersonaNatural('FELIPE ZAPATA GALLEGO', 'FELIPE ZAPATA GALLEGO'));
        $this->assertFalse($lector->esPersonaNatural('Asaderos el llanerazo mo', 'JONATHAN MENDEZ OSORIO'));
        $this->assertFalse($lector->esPersonaNatural('Box Construcciones S.A.S', 'JANS ARANGO'));
    }
}
