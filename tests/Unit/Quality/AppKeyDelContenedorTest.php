<?php

namespace Tests\Unit\Quality;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The APP_KEY of the container is NOT regenerated on every boot.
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

    private function escribirEnv(string $contenido): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'env').'.env';

        file_put_contents($ruta, $contenido);

        return $ruta;
    }

    private function comprobar(string $ruta): int
    {
        $codigo = 0;
        exec('sh '.escapeshellarg($this->script()).' '.escapeshellarg($ruta).' 2>/dev/null', $salida, $codigo);

        return $codigo;
    }

    #[Test]
    public function un_app_key_usable_no_se_toca(): void
    {
        $clave = 'base64:'.base64_encode(random_bytes(32));

        $ruta = $this->escribirEnv("APP_NAME=CRM\nAPP_KEY={$clave}\nDB_DATABASE=minerva\n");

        // 0 means: the key is there, the caller does nothing.
        $this->assertSame(0, $this->comprobar($ruta));

        // The file is not even opened for writing.
        $this->assertStringContainsString($clave, file_get_contents($ruta));

        @unlink($ruta);
    }

    #[Test]
    public function sin_app_key_o_con_uno_invalido_hay_que_generarlo(): void
    {
        $casos = [
            'sin la linea' => "APP_NAME=CRM\nDB_DATABASE=minerva\n",
            'vacio' => "APP_KEY=\nAPP_NAME=CRM\n",
            'sin el prefijo base64' => "APP_KEY=una-clave-cualquiera\n",
            'cortado' => "APP_KEY=base64:abcd\n",
        ];

        foreach ($casos as $nombre => $contenido) {
            $ruta = $this->escribirEnv($contenido);

            // 1 means: there is no usable key, the caller has to generate
            // one. This is the only case in which the key may change.
            $this->assertSame(1, $this->comprobar($ruta), 'Caso: '.$nombre);

            @unlink($ruta);
        }
    }

    #[Test]
    public function el_entrypoint_solo_genera_la_clave_cuando_hace_falta(): void
    {
        $entrypoint = file_get_contents(base_path('docker-entrypoint.sh'));

        // The generation has to be inside a conditional: an unconditional
        // `key:generate --force` is what broke the mailboxes.
        $this->assertStringContainsString('ensure-app-key.sh', $entrypoint);
        $this->assertMatchesRegularExpression(
            '/if sh .*ensure-app-key\.sh.*; then.*?else.*?key:generate --force/s',
            $entrypoint,
            'El APP_KEY se tiene que generar SOLO cuando el script dice que no hay uno utilizable.',
        );
    }

    #[Test]
    public function la_siembra_solo_corre_en_una_instalacion_nueva(): void
    {
        $entrypoint = file_get_contents(base_path('docker-entrypoint.sh'));

        // The seed brings the CSV data and MERGES the duplicate entities:
        // running it on every boot of a live environment mutates data that
        // is already there, and it takes 15 minutes WITH THE API DOWN (the
        // entrypoint waits for it before nginx starts).
        $this->assertMatchesRegularExpression(
            '/if \[ "\$TABLE_COUNT" = "0" \]; then.*?db:seed --force/s',
            $entrypoint,
            'La siembra tiene que correr SOLO cuando la base estaba vacia.',
        );
    }

    #[Test]
    public function las_migraciones_se_aplican_en_cada_arranque(): void
    {
        $entrypoint = file_get_contents(base_path('docker-entrypoint.sh'));

        // A deployment that brings a new migration has to apply it without
        // anyone remembering: the `.migrated` flag made the new migration
        // wait forever.
        $this->assertDoesNotMatchRegularExpression(
            '/if \[ ! -f storage\/framework\/\.migrated \]; then.*?migrate --force/s',
            $entrypoint,
            'Las migraciones no pueden depender del flag: se aplican siempre.',
        );
        $this->assertMatchesRegularExpression(
            '/if php artisan migrate --force 2>&1; then/s',
            $entrypoint,
        );
    }
}
