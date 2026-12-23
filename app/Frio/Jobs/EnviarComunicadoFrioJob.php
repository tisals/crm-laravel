<?php

namespace App\Frio\Jobs;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\PlanificadorEnviosService;
use App\Frio\Services\ReboteService;
use App\Frio\Services\ResolverPlantillasService;
use App\Frio\Services\TokenTrackingService;
use App\Mail\ComunicadoFrioMail;
use App\Models\Seguimiento;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Modules\CRM\Models\Oportunidad;
use Modules\CRM\Models\PipelineEtapa;

/**
 * Sends one email of the sequence.
 *
 * The email goes out through the campaign's OWN account (the credentials
 * are encrypted in the database and decrypted here, in memory, only for
 * the connection), the send is registered as a `seguimiento` and as an
 * event, and the subscriber advances to its next step.
 */
class EnviarComunicadoFrioJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 300;

    public function __construct(
        public int $suscriptorId,
        public int $pasoId,
        // The mailbox this email leaves through. The engine spreads the day
        // among the mailboxes (the provider's limit is per mailbox), so the
        // job has to know which one it is: without this, every email would
        // leave through the account of the campaign.
        public ?int $cuentaId = null,
    ) {}

    public function handle(
        ResolverPlantillasService $resolver,
        PlanificadorEnviosService $planificador,
    ): void {
        $suscriptor = FrioSuscriptor::with(['entidad', 'contacto'])->find($this->suscriptorId);

        if ($suscriptor === null || $suscriptor->estado !== FrioSuscriptor::ESTADO_ACTIVO) {
            return;
        }

        // The engine enqueues every minute and the event that says
        // "already sent" does not exist until the first job goes
        // through: the same subscriber can be queued TWICE for the same
        // step. The one that goes first registers the send, and this
        // one finds it there: the message is sent ONCE.
        $yaEnviado = FrioEvento::query()
            ->where('suscriptor_id', $suscriptor->id)
            ->where('paso_id', $this->pasoId)
            ->where('evento', FrioEvento::CORREO_ENVIADO)
            ->exists();

        // The subscriber is marked as "do not write to this one here":
        // it is being written to by another campaign (the pilot). The
        // queue can hold a job for a while, and the mark can be raised
        // after the job was queued, so the job checks it too.
        if ($suscriptor->estaExcluido()) {
            return;
        }

        $paso = FrioPaso::find($this->pasoId);
        $campania = FrioCampania::with('cuentaCorreo')->find($suscriptor->campania_id);

        if ($paso === null || $campania === null) {
            return;
        }

        // The step may have stopped applying to this recipient while the
        // job waited in the queue: a company does not authorize
        // anything, so the authorization step is not for it. Sending it
        // would send a message that was removed from the campaign.
        if (! $planificador->aplica($paso, $suscriptor)) {
            return;
        }

        // A stopped campaign does not send.
        if (! $campania->activa) {
            return;
        }

        // The mailbox this email leaves through: the one the engine chose
        // (the day is spread among them), or the account of the campaign
        // when the job was queued before (the old jobs, already in the
        // queue, do not carry it).
        $cuenta = $this->cuentaId !== null
            ? FrioCuentaCorreo::find($this->cuentaId)
            : $campania->cuentaCorreo;

        if ($cuenta === null || ! $cuenta->estaConfigurada()) {
            return;
        }

        // The message ALREADY went out (a previous attempt of this same
        // job): it is not sent again, but the step still has to advance.
        // That is what recovers a job whose advance failed after the
        // send: the sequence does not die with the message already sent.
        if (! $yaEnviado) {
            $contenido = $resolver->resolver($paso, $suscriptor, $campania);

            // A message with a hole in it does not go out: "su
            // autoevaluacion dio " says more about the sender than about
            // the recipient. The subscriber stays where it is (it can be
            // fixed and it will be picked up again) and the reason is
            // recorded.
            if (($contenido['placeholders_vacios'] ?? []) !== []) {
                FrioEvento::create([
                    'campania_id' => $campania->id,
                    'suscriptor_id' => $suscriptor->id,
                    'entidad_id' => $suscriptor->entidad_id,
                    'paso_id' => $paso->id,
                    'evento' => FrioEvento::CONTENIDO_INCOMPLETO,
                    'ts' => now(),
                    'meta' => ['placeholders' => $contenido['placeholders_vacios']],
                ]);

                return;
            }

            // The event and the step advance only when the email left.
            // A subscriber without an address is NOT a send: recording it
            // as one would take it out of the sequence forever without
            // it ever having received anything.
            if (! $this->enviar($cuenta, $contenido, $suscriptor, $paso, $campania)) {
                FrioEvento::create([
                    'campania_id' => $campania->id,
                    'suscriptor_id' => $suscriptor->id,
                    'entidad_id' => $suscriptor->entidad_id,
                    'paso_id' => $paso->id,
                    'evento' => FrioEvento::CONTENIDO_INCOMPLETO,
                    'ts' => now(),
                    'meta' => ['motivo' => 'El contacto no tiene direccion de correo.'],
                ]);

                return;
            }

            $this->registrar($contenido, $suscriptor, $paso, $campania, $cuenta, $planificador);
            $this->moverEtapa($suscriptor, $paso, $campania);
        }

        // The step advances only if it has not advanced yet: the job can
        // be run again (a retry) and the second time the step is already
        // behind.
        if ((int) $suscriptor->paso_actual_id !== $this->pasoId) {
            $this->avanzar($suscriptor, $paso, $campania, $planificador);
        }
    }

    /**
     * Sends through the account of the campaign.
     *
     * It returns whether the email ACTUALLY went out. A subscriber with
     * no address is not a send: the event and the step advance only when
     * the message left.
     */
    private function enviar(
        \App\Frio\Models\FrioCuentaCorreo $cuenta,
        array $contenido,
        FrioSuscriptor $suscriptor,
        FrioPaso $paso,
        FrioCampania $campania,
    ): bool {
        // The account's own transport: the credentials are decrypted here
        // and never leave the process. Every account has its OWN mailer
        // (and its own SMTP session): the worker is a long running
        // process and a shared mailer would send through the session of
        // the previous mailbox.
        $destinatario = (string) ($suscriptor->contacto?->email_contacto ?? '');

        if ($destinatario === '') {
            return false;
        }

        // The mailbox does not exist (a bounce said so): the job does not
        // even try, and the subscriber stops here. The engine already
        // leaves these out; this is the last line of defence for the job
        // that was queued before the bounce was recorded.
        if (app(ReboteService::class)->esRebotado($destinatario)) {
            $suscriptor->update([
                'excluido' => true,
                'excluido_motivo' => 'El buzon no existe (rebote)',
                'updated_at' => now(),
            ]);

            return false;
        }

        // The pixel of the open: the only thing of the message that the
        // client fetches by itself. Without it the campaign knows that the
        // mail was sent, but not that it was read.
        $pixel = null;

        if (filled(config('frio.tracking_base'))) {
            $pixel = app(TokenTrackingService::class)->url(
                $suscriptor,
                TokenTrackingService::TIPO_APERTURA,
                (string) $campania->dominio,
            );
        }

        Mail::mailer($cuenta->configurarMailer())
            ->send(new ComunicadoFrioMail(
                $contenido['asunto'],
                $contenido['cuerpo'],
                $destinatario,
                $cuenta->remitente_email,
                $cuenta->remitente_nombre ?: $campania->marca,
                $pixel,
                // The answer goes to the mailbox that a person reads, even
                // though the message leaves through the automatic one.
                $cuenta->reply_to,
                // The address of the unsubscribe: the SAME one that the
                // body links to (the token is created once), so the
                // native button of the mail client and the link of the
                // footer do the same thing.
                app(TokenTrackingService::class)->url(
                    $suscriptor,
                    TokenTrackingService::TIPO_BAJA,
                    (string) $campania->dominio,
                ),
                // The CTA of the step and the label of its button: the
                // copy carries the address, the mailable paints the
                // button (the body leaves escaped).
                $contenido['cta_url'] ?? null,
                $contenido['cta_etiqueta'] ?? null,
            ));

        return true;
    }

    /**
     * Registers the send: the follow-up (the CRM's record of the contact)
     * and the event (the campaign's log).
     */
    private function registrar(
        array $contenido,
        FrioSuscriptor $suscriptor,
        FrioPaso $paso,
        FrioCampania $campania,
        FrioCuentaCorreo $cuenta,
        PlanificadorEnviosService $planificador,
    ): void {
        Seguimiento::create([
            'oportunidad_id' => $suscriptor->entidad_id ? $this->oportunidadId($suscriptor) : null,
            'contacto_id' => $suscriptor->contacto_id,
            'entidad_id' => $suscriptor->entidad_id,
            'tipo' => 'Correo',
            'fecha' => now()->toDateString(),
            'hora' => now()->toDateTimeString(),
            'notas' => 'Campaña '.$campania->codigo.' · paso '.$paso->orden.' · '.mb_substr($contenido['asunto'], 0, 120),
            'estado' => 'Completado',
        ]);

        FrioEvento::create([
            'campania_id' => $campania->id,
            'suscriptor_id' => $suscriptor->id,
            'entidad_id' => $suscriptor->entidad_id,
            'paso_id' => $paso->id,
            'evento' => FrioEvento::CORREO_ENVIADO,
            'ts' => now(),
            // The mailbox it left through: the day is spread among them and
            // the quota of each one is its own, so the log has to say which
            // one was used (without it, the sends cannot be attributed).
            'meta' => ['variante' => $contenido['variante'], 'cuenta_id' => $cuenta->id],
        ]);

        // The quota is counted on the mailbox the email LEFT through, not
        // on the one of the campaign.
        //
        // It matters: the limit of the provider is per mailbox (100/day),
        // and the engine decides what to send from the quota each one has
        // used. Counting every send on the account of the campaign left
        // the other mailbox with a quota of ZERO forever: the engine kept
        // sending through it (it "had" budget) until the provider refused
        // with 451, and the mailbox that did the work never showed its
        // consumption.
        $planificador->contarEnvio($cuenta);
    }

    /**
     * Moves the subscriber to its next step.
     */
    private function avanzar(
        FrioSuscriptor $suscriptor,
        FrioPaso $paso,
        FrioCampania $campania,
        PlanificadorEnviosService $planificador,
    ): void {
        // The next step is the next one that APPLIES: the order alone is
        // not enough, because a step that is off or that is not for this
        // recipient (the authorization of a company) must be jumped over,
        // not queued.
        //
        // Reading it from the subscriber's `proximo_paso_id` breaks when
        // that is empty: it would send the subscriber back to the first
        // step of the campaign.
        $siguiente = $planificador->siguientePasoPara($campania, $paso, $suscriptor);

        $suscriptor->paso_actual_id = $paso->id;
        $suscriptor->proximo_paso_id = $siguiente?->id;
        $suscriptor->envios_total = (int) $suscriptor->envios_total + 1;
        $suscriptor->primer_envio_at = $suscriptor->primer_envio_at ?? now();
        $suscriptor->ultimo_envio_at = now();

        // The group of the subscriber: the RELATION gives the relation,
        // not the row. Without the model, reading the start date of the
        // group threw and the subscriber never advanced.
        $grupo = $suscriptor->grupo_id ? $suscriptor->grupo()->first() : null;

        // The next step is dated with the same rule as the plan (working
        // days): the weekends and the holidays never delay a step and
        // never count as one.
        //
        // A campaign with a plan of its own wins over the wait of the
        // step: its ladder says when each step goes out.
        $suscriptor->proximo_envio_at = $siguiente !== null
            ? $planificador->fechaDelSiguientePaso($campania, $siguiente, $grupo?->inicio_at)
            : null;

        $suscriptor->save();
    }

    /**
     * Moves the opportunity to the stage the step says.
     *
     * The kanban of the pipeline IS the trace of the campaign: a company
     * whose email went out has to be in the "Enviado" column and not in
     * the one it started in. Without this, the board says "nothing
     * happened" while fifty emails are on their way.
     *
     * It never goes BACKWARDS: a company that already registered to the
     * diagnostic stays in its stage.
     */
    private function moverEtapa(
        FrioSuscriptor $suscriptor,
        FrioPaso $paso,
        FrioCampania $campania,
    ): void {
        if ($campania->pipeline_id === null || blank($paso->etapa_destino)) {
            return;
        }

        $etapa = PipelineEtapa::where('pipeline_id', $campania->pipeline_id)
            ->where('nombre', $paso->etapa_destino)
            ->orderBy('orden')
            ->first();

        if ($etapa === null) {
            return;
        }

        $oportunidadId = $this->oportunidadId($suscriptor);

        if ($oportunidadId === null) {
            return;
        }

        $oportunidad = Oportunidad::find($oportunidadId);

        if ($oportunidad === null) {
            return;
        }

        // The stage it is in, by its order in the pipeline.
        $actual = PipelineEtapa::find($oportunidad->pipeline_etapa_id);
        $ordenActual = (int) ($actual->orden ?? 0);

        if ($ordenActual >= (int) $etapa->orden) {
            return;
        }

        $oportunidad->pipeline_etapa_id = $etapa->id;
        $oportunidad->save();
    }

    /**
     * The opportunity of the subscriber (the follow-up hangs from it).
     */
    private function oportunidadId(FrioSuscriptor $suscriptor): ?int
    {
        return \Modules\CRM\Models\Oportunidad::where('entidad_id', $suscriptor->entidad_id)
            ->where('pipeline_id', $suscriptor->campania->pipeline_id ?? 0)
            ->value('id');
    }
}
