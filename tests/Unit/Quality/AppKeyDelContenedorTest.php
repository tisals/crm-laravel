<?php

namespace Tests\Unit\Quality;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The boot of the container: the APP_KEY is NOT regenerated, the seed does
 * NOT run again and the migrations DO run.
 *
 * `php artisan key:generate --force` generates a NEW key always, without
 * looking at the one that is already there. The entrypoint of the
 * container ran it on every start, so every restart changed the key of
 * the application and left every encrypted value in the database
 * orphaned: the passwords of the mailboxes could no longer be read and
 * no mailbox could send.
 *
 * The .env is mounted from the host, so the change reached the worker
 * too, which shares the same file.
 */
class AppKeyDelContenedorTest extends TestCase
{
    private function script(): string
    {
        return base_path('docker/ensure-app-key.sh');
    }

    /**
     * The entrypoint WITHOUT its comments.
     *
     * The assertions are about the CODE, not about the text: a block that
     * is commented out still matches a grep, and that is how a test ends
     * up passing with the behavior turned off.
     */
    private function entrypointSinComentarios(): string
    {
        $codigo = (string) file_get_contents(base_path('docker-entrypoint.sh'));

        return (string) preg_replace('/^\s*#.*$/m', '', $codigo);
    }

    /**
     * Runs the script on a .env written for the test.
     *
     * @return int 0 = usable key, 1 = no usable key, 2 = could not read
     */
    private function comprobar(string $contenido, bool $archivoExiste = true): int
    {
        $ruta = tempnam(sys_get_temp_dir(), 'appkey');

        if (! $archivoExiste) {
            @unlink($ruta);

            $ruta = $ruta.'-inexistente';
        } else {
            file_put_contents($ruta, $contenido);
        }

        $codigo = 0;
        exec('sh '.escapeshellarg($this->script()).' '.escapeshellarg($ruta).' 2>/dev/null', $salida, $codigo);

        @unlink($ruta);

        return $codigo;
    }

    private function claveValida(): string
    {
        return 'base64:'.base64_encode(random_bytes(32));
    }

    #[Test]
    public function una_clave_usable_no_se_toca(): void
    {
        $clave = $this->claveValida();

        $ruta = tempnam(sys_get_temp_dir(), 'appkey');
        file_put_contents($ruta, "APP_NAME=CRM\nAPP_KEY={$clave}\nDB_DATABASE=minerva\n");

        // 0 means: the key is there, the caller does nothing.
        $codigo = 0;
        exec('sh '.escapeshellarg($this->script()).' '.escapeshellarg($ruta).' 2>/dev/null', $salida, $codigo);

        $this->assertSame(0, $codigo);

        // The file was not rewritten: the key is the one that was there.
        $this->assertStringContainsString($clave, (string) file_get_contents($ruta));

        @unlink($ruta);
    }

    #[Test]
    public function reconoce_los_formatos_que_laravel_acepta(): void
    {
        $clave = $this->claveValida();

        // phpdotenv trims the name, takes the quotes away and accepts the
        // "export" prefix: a key that Laravel reads fine has to be
        // recognized here too, or this script asks for a new one and
        // orphans every encrypted value of the database.
        $formatos = [
            'normal' => "APP_KEY={$clave}\n",
            'espacios alrededor' => "APP_KEY = {$clave}\n",
            'export' => "export APP_KEY={$clave}\n",
            'comillado' => "\"APP_KEY\"={$clave}\n",
            'comilla simple' => "'APP_KEY'={$clave}\n",
            'crlf' => "APP_KEY={$clave}\r\n",
        ];

        foreach ($formatos as $nombre => $contenido) {
            $this->assertSame(0, $this->comprobar($contenido), 'Formato: '.$nombre);
        }
    }

    #[Test]
    public function sin_app_key_o_con_uno_invalido_hay_que_generarlo(): void
    {
        $casos = [
            'sin la linea' => "APP_NAME=CRM\nDB_DATABASE=minerva\n",
            'vacio' => "APP_KEY=\nAPP_NAME=CRM\n",
            'sin el prefijo base64' => "APP_KEY=una-clave-cualquiera\n",
            'cortado' => "APP_KEY=base64:abcd\n",
            'base64 que no es base64' => "APP_KEY=base64:".str_repeat('!', 44)."\n",
            'base64 que no son 32 bytes' => "APP_KEY=base64:".base64_encode(random_bytes(16))."\n",
        ];

        foreach ($casos as $nombre => $contenido) {
            // 1 means: there is no usable key, the caller has to generate
            // one. This is the only case in which the key may change.
            $this->assertSame(1, $this->comprobar($contenido), 'Caso: '.$nombre);
        }
    }

    #[Test]
    public function un_archivo_que_no_se_puede_leer_no_pide_una_clave_nueva(): void
    {
        // 2 means: the file could not be read. The caller must NOT
        // generate a key: a key that changes without reason orphans every
        // encrypted value of the database.
        $this->assertSame(2, $this->comprobar('', archivoExiste: false));
    }

    #[Test]
    public function el_entrypoint_solo_genera_la_clave_cuando_hace_falta(): void
    {
        $codigo = $this->entrypointSinComentarios();

        $this->assertStringContainsString('ensure-app-key.sh', $codigo);

        // The exit code of the script decides, and it is captured.
        $this->assertMatchesRegularExpression(
            '/CODIGO_APP_KEY=0\s+sh .*ensure-app-key\.sh.*\|\| CODIGO_APP_KEY=\$\?/',
            $codigo,
            'El codigo del script tiene que decidir si se genera la clave.',
        );

        // The generation is NOT at the top level: it is inside the branch
        // of "there is no usable key" (a call at the start of the line
        // would run on EVERY boot, which is the bug).
        $this->assertDoesNotMatchRegularExpression(
            '/^php artisan key:generate --force/m',
            $codigo,
            'La clave no se puede generar sin mirar el script.',
        );

        // And when the file could not be read, the container stops: it is
        // better than starting with a key that orphans the data.
        $this->assertMatchesRegularExpression(
            '/else\s+echo "-> ERROR: no se pudo leer el APP_KEY[\s\S]*?exit 1/',
            $codigo,
        );
    }

    #[Test]
    public function la_siembra_solo_corre_cuando_la_base_esta_vacia(): void
    {
        $codigo = $this->entrypointSinComentarios();

        // The emptiness is decided by the command (which uses the same
        // credentials as the application), not by a flag or a count that
        // a failure could turn into "empty".
        $this->assertStringContainsString('crm:base-vacia', $codigo);

        $this->assertMatchesRegularExpression(
            '/if \[ "\$CODIGO_BASE" = "0" \]; then.*?db:seed --force/s',
            $codigo,
            'La siembra tiene que correr SOLO cuando la base estaba vacia.',
        );
    }

    #[Test]
    public function las_migraciones_se_aplican_en_cada_arranque(): void
    {
        $codigo = $this->entrypointSinComentarios();

        // A deployment that brings a new migration has to apply it without
        // anyone remembering: the `.migrated` flag made the new migration
        // wait forever.
        $this->assertDoesNotMatchRegularExpression(
            '/if \[ ! -f storage\/framework\/\.migrated \]; then.*?migrate --force/s',
            $codigo,
            'Las migraciones no pueden depender del flag: se aplican siempre.',
        );

        $this->assertMatchesRegularExpression('/php artisan migrate --force/', $codigo);

        // And if they cannot be applied, the container does not start:
        // serving the API with an old schema is worse than not serving.
        $this->assertMatchesRegularExpression(
            '/MIGRADO=0[\s\S]*?MIGRATION FAILED[\s\S]*?exit 1/',
            $codigo,
        );
    }

    #[Test]
    public function el_comando_de_la_base_distingue_vacia_de_con_datos(): void
    {
        // The database of the test has the schema (RefreshDatabase): the
        // command has to say "there is data" (1), so the seed does not run.
        $this->artisan('crm:base-vacia')->assertExitCode(1);
    }
}
