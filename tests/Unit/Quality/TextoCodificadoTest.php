<?php

namespace Tests\Unit\Quality;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * El texto del codigo no puede quedar doblemente codificado.
 *
 * Un archivo esta en UTF-8, pero el TEXTO dentro puede quedar codificado
 * dos veces (UTF-8 -> latin-1 -> UTF-8): 'codigo' con la 'o' acentuada
 * partida en dos caracteres, o un guion largo que aparece como tres
 * caracteres raros. Se ve en la pantalla y es una falta de respeto por
 * quien lee.
 *
 * La deteccion mira los caracteres que ENCABEZAN una secuencia doble
 * codificada: son el byte cp1252 del primer byte UTF-8 del texto original
 * (C3, E2, F0, D0). Se arman con chr() a proposito: escribirlos como
 * literales en este archivo lo haria ofensor de si mismo.
 *
 * Ojo: los bytes E2 80 NO sirven como detector: son legitimos en UTF-8
 * (el guion largo, la viñeta, las comillas curvas) y detectarlos marca
 * archivos sanos.
 */
class TextoCodificadoTest extends TestCase
{
    /**
     * Archivos donde el mojibake es INTENCIONAL: el importador de CSV
     * tiene un mapa de caracteres mal codificados ('a' con acento partido
     * => 'a', 'o' con acento partido => 'o') para limpiar los CSV que
     * exporta la gente. Arreglar ese archivo ROMPERIA la limpieza.
     */
    private const EXCEPTO = ['OportunidadCsvImportUseCase'];

    #[Test]
    public function el_codigo_no_tiene_texto_doblemente_codificado(): void
    {
        $raiz = dirname(__DIR__, 3);
        $carpetas = ['app', 'Modules', 'tests', 'database', 'routes', 'config'];

        // Los encabezados de una secuencia doble codificada, por su code point.
        // mb_chr() y no chr(): el patron tiene que ser UTF-8 valido.
        $encabezados = array_map(fn (int $cp) => mb_chr($cp, 'UTF-8'), [0xC3, 0xC2, 0xE2, 0xF0, 0xD0, 0xEF]);

        // Lo que puede seguir a un encabezado roto: un caracter del rango
        // 0x80-0xBF de cp1252 (los acentos partidos) o de los especiales de
        // cp1252 (comillas, guiones, elipsis, viñeta, trademark).
        $continuacion = '[\x{80}-\x{BF}\x{2019}\x{2013}\x{2014}\x{2026}\x{20AC}\x{201C}\x{201D}\x{2022}\x{2122}\x{201A}\x{201E}]';

        $ofensores = [];

        foreach ($carpetas as $carpeta) {
            $ruta = $raiz.DIRECTORY_SEPARATOR.$carpeta;

            if (! is_dir($ruta)) {
                continue;
            }

            $archivos = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($ruta, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($archivos as $archivo) {
                if (! $archivo->isFile() || $archivo->getExtension() !== 'php') {
                    continue;
                }

                $nombre = $archivo->getPathname();

                foreach (self::EXCEPTO as $excepto) {
                    if (str_contains($nombre, $excepto)) {
                        continue 2;
                    }
                }

                // El archivo que detecta el problema no puede ser un ofensor.
                if (str_contains($nombre, 'TextoCodificadoTest')) {
                    continue;
                }

                $contenido = (string) file_get_contents($nombre);

                foreach ($encabezados as $encabezado) {
                    // Es texto roto solo si el encabezado va seguido de un
                    // byte de continuacion UTF-8 (0x80-0xBF en cp1252) o de
                    // un caracter de cp1252 que sigue siendo continuacion.
                    $patron = '/' . $encabezado . $continuacion . '/u';

                    if (preg_match($patron, $contenido) === 1) {
                        $ofensores[] = str_replace($raiz.DIRECTORY_SEPARATOR, '', $nombre);

                        break;
                    }
                }
            }
        }

        $this->assertSame(
            [],
            $ofensores,
            "Estos archivos tienen texto doblemente codificado (asi se ve en la pantalla):\n"
            .implode("\n", $ofensores)
        );
    }
}
