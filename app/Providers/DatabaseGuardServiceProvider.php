<?php

namespace App\Providers;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * La guarda de la base de datos.
 *
 * `minerva` es PRODUCCIÓN. Un `php artisan migrate:fresh --force` contra
 * ella borra empresas, contactos, oportunidades, la campaña y los
 * permisos: el trabajo de meses, en un comando de un segundo.
 *
 * Esta clase hace que los comandos que DESTRUYAN datos solo corran
 * contra una base de pruebas (por nombre). Es la capa de CÓDIGO: no
 * alcanza si el usuario de base de datos tiene privilegio de DROP (la
 * app hoy se conecta como root), por eso la primera capa es el permiso.
 *
 * Para correrlos a propósito: ALLOW_DESTRUCTIVE_DB_OPS=1 (queda en el log).
 */
class DatabaseGuardServiceProvider extends \Illuminate\Support\ServiceProvider
{
    public function __construct(Application $app)
    {
        parent::__construct($app);
    }

    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Event::listen(CommandStarting::class, function (CommandStarting $evento): void {
            $this->vigilar($evento);
        });
    }

    /**
     * Decide si el comando puede seguir.
     */
    private function vigilar(CommandStarting $evento): void
    {
        if (! config('database_guard.enabled', true)) {
            return;
        }

        // En Laravel 12 el evento trae el NOMBRE del comando, la entrada y
        // la salida.
        $comando = (string) $evento->command;

        if ($comando === '' || ! in_array($comando, (array) config('database_guard.blocked_commands', []), true)) {
            return;
        }

        $base = $this->nombreDeLaBase();

        if ($this->esBaseDePruebas($base)) {
            return;
        }

        if ($this->hayPuertaDeSalida()) {
            Log::warning('database-guard', [
                'comando' => $comando,
                'base' => $base,
                'mensaje' => 'Comando destructivo ejecutado con la puerta de salida abierta.',
            ]);

            $evento->output->writeln(sprintf(
                '<comment>⚠  %s contra "%s": la puerta de salida %s está abierta (queda en el log).</comment>',
                $comando,
                $base,
                config('database_guard.escape_hatch')
            ));

            return;
        }

        Log::warning('database-guard', [
            'comando' => $comando,
            'base' => $base,
            'mensaje' => 'Comando destructivo BLOQUEADO: la base no es de pruebas.',
        ]);

        throw new RuntimeException($this->mensaje($comando, $base));
    }

    /**
     * The database the command would touch.
     */
    public function nombreDeLaBase(): string
    {
        $conexion = (string) config('database.default');
        $base = config("database.connections.{$conexion}.database");

        return is_string($base) ? $base : '';
    }

    /**
     * Whether the database is one of the test ones.
     */
    public function esBaseDePruebas(?string $base): bool
    {
        if ($base === null || $base === '') {
            return false;
        }

        // La base en memoria es siempre de pruebas.
        if ($base === ':memory:') {
            return true;
        }

        // Una base de producción no es de pruebas, aunque el nombre lo parezca.
        if ($this->coincideConAlguno($base, (array) config('database_guard.production_databases', []))) {
            return false;
        }

        return $this->coincideConAlguno($base, (array) config('database_guard.test_database_patterns', []));
    }

    /**
     * Whether the name matches one of the patterns (* and ?).
     */
    private function coincideConAlguno(string $base, array $patrones): bool
    {
        foreach ($patrones as $patron) {
            $escapado = str_replace(['\*', '\?'], ['.*', '.'], preg_quote((string) $patron, '/'));

            if (preg_match('/^'.$escapado.'$/i', $base) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the owner opened the door on purpose.
     */
    private function hayPuertaDeSalida(): bool
    {
        $variable = (string) config('database_guard.escape_hatch');

        if ($variable === '') {
            return false;
        }

        $valor = env($variable);

        return $valor !== null && $valor !== false && $valor !== '' && $valor !== '0';
    }

    /**
     * The message that says what to do instead.
     */
    private function mensaje(string $comando, string $base): string
    {
        $pruebas = 'crm_testing_mine';

        return implode(PHP_EOL, [
            '',
            '════════════════════════════════════════════════════════════',
            " ⛔ $comando está BLOQUEADO: la base \"$base\" NO es una base de pruebas.",
            '════════════════════════════════════════════════════════════',
            " La base \"$base\" es la de PRODUCCIÓN: un $comando la vacía.",
            ' Para las pruebas usá la base aislada:',
            "   docker exec -e DB_DATABASE=$pruebas minerva-backend \\",
            "     php artisan $comando --force",
            ' Si de verdad querés tocar la base de producción (y sabés lo que',
            ' hacés), abrí la puerta de salida:',
            "   ALLOW_DESTRUCTIVE_DB_OPS=1 php artisan $comando --force",
            ' (queda registrado en el log).',
            '════════════════════════════════════════════════════════════',
            '',
        ]);
    }
}
