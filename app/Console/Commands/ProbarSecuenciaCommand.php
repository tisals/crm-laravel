<?php

namespace App\Console\Commands;

use App\Frio\Jobs\EnviarComunicadoFrioJob;
use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\CopiaCampanaTisVariante;
use App\Frio\Services\PlanificadorEnviosService;
use App\Frio\Services\ReboteService;
use App\Frio\Services\ResolverPlantillasService;
use App\Frio\Services\TokenTrackingService;
use App\Mail\ComunicadoFrioMail;
use App\Models\Entidad;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Modules\CRM\Models\Contacto;

/**
 * Sends the WHOLE sequence to one address, as a test.
 *
 * It is the way to check that the variables come out right before a real
 * send: every step is rendered with the resolver (the same one the engine
 * uses) and sent through the account of the campaign, with the tracking
 * links and the pixel, so the recipient can click them and the tracking
 * registers it.
 *
 * The subscriber lives in a campaign of its own (`PRUEBA`, inactive): the
 * engine never writes to it and the audience of the real campaign does not
 * move.
 */
class ProbarSecuenciaCommand extends Command
{
    protected $signature = 'crm:frio-probar-secuancia
                            {email : La direccion donde llega la prueba}
                            {--campana=TIS-200 : La campana de la que se copia la secuencia}
                            {--desde=0 : Solo los pasos desde este numero (para reanudar una prueba a medias)}
                            {--hasta=0 : Solo los pasos hasta este numero (0 = todos)}
                            {--mostrar : Ademas de mandar, imprime el cuerpo resuelto}';

    protected $description = 'Manda la secuencia completa a una direccion para revisar las variables';

    public function handle(): int
    {
        $email = trim((string) $this->argument('email'));
        $codigo = trim((string) $this->option('campana'));

        $campania = FrioCampania::where('codigo', $codigo)->first();

        if ($campania === null) {
            $this->error("No existe la campana {$codigo}.");

            return self::FAILURE;
        }

        $suscriptor = $this->suscriptorDePrueba($email, $campania);
        $cuenta = $campania->cuentaCorreo;

        if ($cuenta === null || ! $cuenta->estaConfigurada()) {
            $this->error('La campana no tiene una cuenta de correo lista.');

            return self::FAILURE;
        }

        $pasos = FrioPaso::where('campania_id', $campania->id)->orderBy('orden')->get();

        if ($pasos->isEmpty()) {
            $this->error('La campana no tiene pasos.');

            return self::FAILURE;
        }

        foreach ($pasos as $paso) {
            if ((int) $paso->orden < (int) $this->option('desde')) {
                continue;
            }

            // El rango: para mandar UN solo paso (el primero, que es el
            // que ve una persona de verdad) sin inundar la bandeja.
            $hasta = (int) $this->option('hasta');

            if ($hasta > 0 && (int) $paso->orden > $hasta) {
                continue;
            }

            // A step already sent to this address is not sent again: the
            // test can be resumed (the provider's daily limit forces it)
            // without the recipient receiving the same message twice.
            $clave = 'prueba-secuancia:'.$email.':'.$paso->orden;

            if (Cache::get($clave)) {
                $this->line(sprintf('  paso %d | ya se habia enviado | %s', $paso->orden, $paso->asunto));

                continue;
            }

            $contenido = app(ResolverPlantillasService::class)->resolver($paso, $suscriptor, $campania);

            if (($contenido['placeholders_vacios'] ?? []) !== []) {
                $this->warn(sprintf(
                    '  paso %d: NO se manda, hay placeholders sin resolver (%s)',
                    $paso->orden,
                    implode(', ', $contenido['placeholders_vacios'])
                ));

                continue;
            }

            $pixel = filled(config('frio.tracking_base'))
                ? app(TokenTrackingService::class)->url($suscriptor, TokenTrackingService::TIPO_APERTURA, (string) $campania->dominio)
                : null;

            try {
                $mailer = $cuenta->configurarMailer();

                Mail::mailer($mailer)->send(new ComunicadoFrioMail(
                    $contenido['asunto'],
                    $contenido['cuerpo'],
                    $email,
                    $cuenta->remitente_email,
                    $cuenta->remitente_nombre ?: $campania->marca,
                    $pixel,
                    $cuenta->reply_to,
                    // The same header that the real send carries: a test
                    // that goes out without it would not prove that the
                    // native unsubscribe button of the client works.
                    app(TokenTrackingService::class)->url(
                        $suscriptor,
                        TokenTrackingService::TIPO_BAJA,
                        (string) $campania->dominio,
                    ),
                    // The same CTA the real send carries: a test that goes
                    // out without it would not show the button.
                    $contenido['cta_url'] ?? null,
                    $contenido['cta_etiqueta'] ?? null,
                ));

                $this->info(sprintf('  paso %d | enviado | %s', $paso->orden, $contenido['asunto']));

                Cache::put($clave, true, now()->addDays(3));
            } catch (\Throwable $e) {
                $this->error(sprintf('  paso %d | NO se pudo enviar: %s', $paso->orden, $e->getMessage()));
            }

            if ($this->option('mostrar')) {
                $this->newLine();
                $this->line('  ---- cuerpo resuelto ----');
                foreach (explode("\n", $contenido['cuerpo']) as $linea) {
                    $this->line('  '.$linea);
                }
                $this->line('  ---- fin ----');
                $this->newLine();
            }
        }

        return self::SUCCESS;
    }

    /**
     * The subscriber of the test: a contact with that address inside a
     * campaign of its own, inactive, so nothing of the real audience moves.
     */
    private function suscriptorDePrueba(string $email, FrioCampania $campania): FrioSuscriptor
    {
        $prueba = FrioCampania::where('codigo', 'PRUEBA')->first();

        if ($prueba === null) {
            $prueba = FrioCampania::create([
                'nombre' => 'PRUEBA (no es una campana real)',
                'codigo' => 'PRUEBA',
                'marca' => $campania->marca,
                'dominio' => $campania->dominio,
                'tope_diario' => 50,
                'activa' => false,
                'cuenta_correo_id' => $campania->cuenta_correo_id,
                'diagnostico_url' => $campania->diagnostico_url,
                'agenda_url' => $campania->agenda_url,
                'boletin_url' => $campania->boletin_url,
            ]);

            foreach (CopiaCampanaTisVariante::pasos() as $datos) {
                FrioPaso::create($datos + [
                    'campania_id' => $prueba->id,
                    'estado' => FrioPaso::ESTADO_APROBADO,
                    'activo' => false,
                    'copy_hash' => \App\Frio\Services\CopiaCampanaTis::hashDe($datos),
                ]);
            }
        }

        $contacto = Contacto::where('email_contacto', $email)->first();

        if ($contacto === null) {
            $entidad = Entidad::create([
                'tipo_persona' => 'Juridica',
                'tipo_id' => 'NIT',
                'identificacion' => 'PRUEBA-'.uniqid(),
                'nombre' => 'Empresa de prueba',
                'estado' => 'Prospecto',
                'linea_negocio' => $campania->marca,
            ]);

            $contacto = Contacto::create([
                'entidad_id' => $entidad->id,
                'nombres' => 'Prueba',
                'apellidos' => 'Tecnoinnsoft',
                'email_contacto' => $email,
                'estado' => 'Activo',
            ]);
        }

        $suscriptor = FrioSuscriptor::where('campania_id', $prueba->id)
            ->where('contacto_id', $contacto->id)
            ->first();

        if ($suscriptor === null) {
            $suscriptor = FrioSuscriptor::create([
                'campania_id' => $prueba->id,
                'entidad_id' => $contacto->entidad_id,
                'contacto_id' => $contacto->id,
                'tipo_destinatario' => 'institucional',
                'base_legal' => 'b2b_institucional',
                'autorizacion_estado' => FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
                'estado' => FrioSuscriptor::ESTADO_ACTIVO,
                'excluido' => true,
                'excluido_motivo' => 'Suscriptor de prueba',
                'proximo_envio_at' => now(),
            ]);
        }

        return $suscriptor;
    }
}
