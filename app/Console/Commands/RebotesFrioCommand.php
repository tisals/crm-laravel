<?php

namespace App\Console\Commands;

use App\Frio\Services\ReboteService;
use Illuminate\Console\Command;

/**
 * Records the mailboxes that do not exist (the bounces of a cold
 * campaign).
 *
 * The bounce arrives by EMAIL to the sender's inbox, as a reply of the
 * server: "550-5.1.1 The email account that you tried to reach does not
 * exist". Nothing in the CRM knew about it, so the next step of the
 * sequence wrote to the same dead address, and the big campaign would
 * pick it up again from the spreadsheet.
 *
 * This command is the mouth of that information: it records the dead
 * mailbox (and its reason), it excludes the subscribers of that mailbox
 * (the sequence stops there) and it keeps the audience of the next
 * campaign from picking it up.
 *
 * Usage:
 *   crm:frio-rebote --email=alguien@empresa.com --codigo=550-5.1.1
 *   crm:frio-rebote --archivo=rebotes.txt --codigo=550-5.1.1
 */
class RebotesFrioCommand extends Command
{
    protected $signature = 'crm:frio-rebote
        {--email=* : The mailbox that does not exist (repeatable, or comma separated)}
        {--archivo= : A file with one mailbox per line (the paste of the inbox)}
        {--codigo= : What the server said: "550-5.1.1", "550 5.4.1", ...}
        {--motivo= : What the server said, in its words}
        {--reactivar : Undo: the mailbox is alive again}';

    protected $description = 'Registra los buzones que no existen (rebotes del correo en frio) y detiene la secuencia de esos destinatarios';

    public function handle(ReboteService $rebotes): int
    {
        $emails = $this->emails();

        if ($emails === []) {
            $this->error('Indica los buzones con --email= (o un archivo con --archivo=).');

            return self::FAILURE;
        }

        $codigo = $this->option('codigo');
        $motivo = $this->option('motivo');

        if ($this->option('reactivar')) {
            foreach ($emails as $email) {
                \App\Frio\Models\EmailRebote::where('email', $email)->delete();
            }

            $this->info(count($emails).' buzon(es) vuelve(n) a estar vivo(s).');

            return self::SUCCESS;
        }

        $this->info('Registrando '.count($emails).' rebote(s)...');

        foreach ($emails as $email) {
            $resultado = $rebotes->registrar($email, $codigo, $motivo);

            if (! $resultado['rebote']) {
                $this->warn("  {$email}: no es una direccion valida.");

                continue;
            }

            $this->line("  {$email}: buzon muerto (".($codigo ?: 'sin codigo')."), "
                .$resultado['suscriptores'].' suscriptor(es) detenido(s), '
                .$resultado['contactos'].' contacto(s) marcados.');
        }

        $this->newLine();
        $this->info('Los buzones muertos no entran en la audiencia de las campanas siguientes.');

        return self::SUCCESS;
    }

    /**
     * The mailboxes of the command: the ones of --email and the ones of
     * the file, without duplicates.
     *
     * @return array<int, string>
     */
    private function emails(): array
    {
        $emails = [];

        foreach ((array) $this->option('email') as $crudo) {
            foreach (explode(',', (string) $crudo) as $email) {
                $email = strtolower(trim($email));

                if ($email !== '') {
                    $emails[] = $email;
                }
            }
        }

        $archivo = $this->option('archivo');

        if (is_string($archivo) && $archivo !== '' && is_file($archivo)) {
            foreach (file($archivo, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $linea) {
                // A pasted bounce has more than the address in the line.
                if (preg_match('/[\w.+-]+@[\w.-]+\.\w+/', $linea, $coincidencias)) {
                    $emails[] = strtolower($coincidencias[0]);
                }
            }
        }

        return array_values(array_unique($emails));
    }
}
