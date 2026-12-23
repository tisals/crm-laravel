<?php

namespace Tests\Feature;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * La guarda de la base de datos.
 *
 * `minerva` es PRODUCCIÓN. Un `migrate:fresh --force` contra ella borra
 * empresas, contactos, oportunidades, la campaña y los permisos: el trabajo
 * de meses, en un comando de un segundo.
 *
 * La guarda se prueba por su DECISIÓN, no corriendo el comando: si la
 * guarda fallara, el test borraría la base de verdad.
 */
class DatabaseGuardTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('ALLOW_DESTRUCTIVE_DB_OPS');
        unset($_ENV['ALLOW_DESTRUCTIVE_DB_OPS'], $_SERVER['ALLOW_DESTRUCTIVE_DB_OPS']);

        parent::tearDown();
    }

    #[Test]
    public function un_comando_destructivo_no_corre_contra_una_base_de_produccion(): void
    {
        $this->conBase('minerva');

        $this->expectExceptionMessage('BLOQUEADO');

        $this->disparar('migrate:fresh');
    }

    #[Test]
    public function la_base_de_produccion_no_pasa_por_base_de_pruebas_por_el_nombre(): void
    {
        $this->conBase('minerva_test');

        $this->expectExceptionMessage('BLOQUEADO');

        $this->disparar('migrate:fresh');
    }

    #[Test]
    public function los_comandos_destructivos_corren_contra_una_base_de_pruebas(): void
    {
        $this->conBase('crm_testing_mine');

        // No tiene que pasar nada: si pasara, el test truena.
        $this->disparar('migrate:fresh');
        $this->disparar('migrate:reset');
        $this->disparar('db:wipe');

        $this->assertTrue(true);
    }

    #[Test]
    public function la_puerta_de_salida_permite_el_comando_destructivo(): void
    {
        $this->conBase('minerva');

        putenv('ALLOW_DESTRUCTIVE_DB_OPS=1');

        $this->disparar('migrate:fresh');

        $this->assertTrue(true);
    }

    #[Test]
    public function los_comandos_que_no_destroyen_pasan_siempre(): void
    {
        $this->conBase('minerva');

        // El entrypoint corre `migrate` en cada arranque y `db:seed` en
        // una base vacia: esos NO se pueden bloquear.
        $this->disparar('migrate');
        $this->disparar('db:seed');

        $this->assertTrue(true);
    }

    /**
     * The database the guard has to judge.
     */
    private function conBase(string $base): void
    {
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => $base,
        ]);
    }

    /**
     * Fires the console event WITHOUT running the command.
     */
    private function disparar(string $comando): void
    {
        $entrada = new ArrayInput(['command' => $comando]);
        $salida = new BufferedOutput();

        Event::dispatch(new CommandStarting($comando, $entrada, $salida));
    }
}
