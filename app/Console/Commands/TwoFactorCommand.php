<?php

namespace App\Console\Commands;

use App\Models\Usuario;
use Illuminate\Console\Command;

/**
 * Prende (o apaga) el segundo factor por correo de un usuario.
 *
 *   php artisan two-factor:enable admin@tecnoinnsoft.dev
 *   php artisan two-factor:enable admin@tecnoinnsoft.dev --correo=otro@tecnoinnsoft.dev
 *   php artisan two-factor:disable admin@tecnoinnsoft.dev
 */
class TwoFactorCommand extends Command
{
    protected $signature = 'two-factor:enable {email} {--correo= : A donde llega el codigo (vacio = su correo)} {--disable : Apaga el segundo factor}';

    protected $description = 'Prende o apaga el segundo factor por correo de un usuario';

    public function handle(): int
    {
        $email = trim((string) $this->argument('email'));
        $usuario = Usuario::where('email', $email)->first();
        if (! $usuario) {
            $this->error("No existe el usuario {$email}.");

            return self::FAILURE;
        }

        if ($this->option('disable')) {
            $usuario->two_factor_enabled = false;
            $usuario->save();
            $this->info("Segundo factor apagado para {$email}.");

            return self::SUCCESS;
        }

        $destino = trim((string) ($this->option('correo') ?? ''));
        $usuario->two_factor_enabled = true;
        $usuario->two_factor_email = $destino !== '' ? $destino : null;
        $usuario->save();

        $this->info("Segundo factor prendido para {$email}.");
        $this->line('  El codigo llega a: '.($usuario->two_factor_email ?? $usuario->email));

        return self::SUCCESS;
    }
}
