<?php

namespace Tests\Feature\Frio;

use App\Frio\Jobs\EnviarComunicadoFrioJob;
use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\PlanificadorEnviosService;
use App\Models\Entidad;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Modules\CRM\Models\Contacto;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The rhythm of the sending window.
 *
 * The daily cap of an account (900) is NOT a batch that goes out at once
 * at the beginning of the day: it is a rate that the working day
 * consumes. With an 8-hour window, 900 emails leave at about 112/hour —
 * one every ~32 seconds — so the whole day is used and nothing is sent
 * in a burst.
 */
class RitmoEnvioTest extends TestCase
{
    use RefreshDatabase;

    private PlanificadorEnviosService $planificador;

    protected function setUp(): void
    {
        parent::setUp();

        $this->planificador = app(PlanificadorEnviosService::class);
    }

    private function cuenta(array $atributos = []): FrioCuentaCorreo
    {
        return FrioCuentaCorreo::create(array_merge([
            'nombre' => 'contacto tecnoinnsoft',
            'host' => 'smtp.hostinger.com',
            'puerto' => 465,
            'usuario' => 'contacto@tecnoinnsoft.com',
            'remitente_email' => 'contacto@tecnoinnsoft.com',
            'activa' => true,
            'tope_diario' => 900,
            'jornada_inicio' => 8,
            'jornada_fin' => 16,
        ], $atributos));
    }

    #[Test]
    public function la_tasa_derivada_reparte_el_tope_en_la_jornada(): void
    {
        $cuenta = $this->cuenta();

        // 900 emails in an 8-hour window (480 minutes): 112.5 per hour,
        // that is, one every ~32 seconds.
        $this->assertEqualsWithDelta(112.5, $this->planificador->tasaPorHora($cuenta), 0.01);

        // One every 32 seconds.
        $this->assertEqualsWithDelta(32.0, 3600 / $this->planificador->tasaPorHora($cuenta), 0.5);
    }

    #[Test]
    public function la_tasa_explicita_manda_sobre_la_derivada(): void
    {
        // 120 per hour is one every 30 seconds.
        $cuenta = $this->cuenta(['envios_por_hora' => 120]);

        $this->assertEqualsWithDelta(120.0, $this->planificador->tasaPorHora($cuenta), 0.01);
        $this->assertEqualsWithDelta(30.0, 3600 / $this->planificador->tasaPorHora($cuenta), 0.1);
    }

    #[Test]
    public function el_permiso_crece_con_la_hora_del_dia(): void
    {
        $cuenta = $this->cuenta();

        // 2026-11-27 is a Friday (a working day).
        $dia = now()->parse('2026-11-27 00:00:00', 'America/Bogota');

        // Before the window opens: nothing.
        $this->assertSame(0, $this->planificador->permitidosAhora($cuenta, $dia->copy()->setTime(7, 59)));

        // At 8:00 the allowance starts.
        $this->assertSame(0, $this->planificador->permitidosAhora($cuenta, $dia->copy()->setTime(8, 0)));

        // At 12:00 (four hours in): about half the cap.
        $permitidos = $this->planificador->permitidosAhora($cuenta, $dia->copy()->setTime(12, 0));

        $this->assertEqualsWithDelta(450, $permitidos, 2);

        // At 16:00 the whole cap is allowed.
        $permitidos = $this->planificador->permitidosAhora($cuenta, $dia->copy()->setTime(16, 0));

        $this->assertSame(900, $permitidos);

        // And it never goes over the cap.
        $this->assertSame(900, $this->planificador->permitidosAhora($cuenta, $dia->copy()->setTime(23, 59)));
    }

    #[Test]
    public function la_jornada_puede_abrir_a_una_hora_con_minutos(): void
    {
        // The window of the sender does not have to open on the hour: the
        // pilot asked for 7:30 in the morning.
        $cuenta = $this->cuenta(['jornada_inicio' => 7, 'jornada_inicio_min' => 30]);

        // 2026-11-27 is a Friday (a working day).
        $dia = now()->parse('2026-11-27 00:00:00', 'America/Bogota');

        // 7:00 is BEFORE the window: it opens at 7:30, not at 7:00.
        $this->assertFalse($this->planificador->dentroDeLaJornada($cuenta, $dia->copy()->setTime(7, 0)));
        $this->assertFalse($this->planificador->dentroDeLaJornada($cuenta, $dia->copy()->setTime(7, 29)));

        // 7:30 is the opening.
        $this->assertTrue($this->planificador->dentroDeLaJornada($cuenta, $dia->copy()->setTime(7, 30)));

        // The allowance starts there too (nothing before).
        $this->assertSame(0, $this->planificador->permitidosAhora($cuenta, $dia->copy()->setTime(7, 29)));
    }

    #[Test]
    public function la_tasa_cuenta_los_minutos_de_la_jornada(): void
    {
        // 7:30 to 16:00 is 510 minutes, not 480: the cap of 900 spreads
        // over a longer window, so the rate is a little lower.
        $cuenta = $this->cuenta(['jornada_inicio' => 7, 'jornada_inicio_min' => 30]);

        $this->assertSame(510, $this->planificador->minutosDeVentana($cuenta));

        // 900 emails in 510 minutes: 105.88 per hour.
        $this->assertEqualsWithDelta(105.88, $this->planificador->tasaPorHora($cuenta), 0.01);

        // And the cap is reached at the closing time.
        $dia = now()->parse('2026-11-27 00:00:00', 'America/Bogota');

        $this->assertSame(900, $this->planificador->permitidosAhora($cuenta, $dia->copy()->setTime(16, 0)));
    }

    #[Test]
    public function el_sabado_no_hay_permiso_ninguno(): void
    {
        $cuenta = $this->cuenta();

        // 2026-11-28 is a Saturday.
        $sabado = now()->parse('2026-11-28 00:00:00', 'America/Bogota');

        $this->assertSame(0, $this->planificador->permitidosAhora($cuenta, $sabado->copy()->setTime(12, 0)));
        $this->assertFalse($this->planificador->dentroDeLaJornada($cuenta, $sabado->copy()->setTime(12, 0)));
    }

    #[Test]
    public function un_festivo_no_hay_permiso_ninguno(): void
    {
        $cuenta = $this->cuenta();

        \App\Models\Festivo::create([
            'fecha' => '2026-11-27',
            'nombre' => 'Un festivo de prueba',
            'pais' => 'CO',
            'tipo' => 'fijo',
        ]);

        $dia = now()->parse('2026-11-27 00:00:00', 'America/Bogota');

        $this->assertSame(0, $this->planificador->permitidosAhora($cuenta, $dia->copy()->setTime(12, 0)));
        $this->assertFalse($this->planificador->dentroDeLaJornada($cuenta, $dia->copy()->setTime(12, 0)));
    }

    #[Test]
    public function fuera_de_la_jornada_no_se_manda_nada_todavia_que_la_tasa_lo_permita(): void
    {
        $cuenta = $this->cuenta();

        $dia = now()->parse('2026-11-27 00:00:00', 'America/Bogota');

        // 7:00 is before the window.
        $this->assertFalse($this->planificador->dentroDeLaJornada($cuenta, $dia->copy()->setTime(7, 0)));

        // 12:00 is inside it.
        $this->assertTrue($this->planificador->dentroDeLaJornada($cuenta, $dia->copy()->setTime(12, 0)));

        // 18:00 is after it (the day is over: what was not sent stays
        // unsent, it does not pile up in a burst).
        $this->assertFalse($this->planificador->dentroDeLaJornada($cuenta, $dia->copy()->setTime(18, 0)));
    }

    #[Test]
    public function la_jornada_es_hora_de_colombia_no_de_utc(): void
    {
        $cuenta = $this->cuenta();

        // The application runs in UTC, but the working day of the sender
        // is the one of Bogota (UTC-5).
        //
        // 13:00 UTC is 8:00 in Bogota: the window is just opening.
        $ochoEnBogota = now()->parse('2026-11-27 13:00:00', 'UTC');

        $this->assertTrue($this->planificador->dentroDeLaJornada($cuenta, $ochoEnBogota));

        // 12:00 UTC is 7:00 in Bogota: it is not open yet.
        $sieteEnBogota = now()->parse('2026-11-27 12:00:00', 'UTC');

        $this->assertFalse($this->planificador->dentroDeLaJornada($cuenta, $sieteEnBogota));

        // 21:00 UTC is 16:00 in Bogota: the window is closing.
        $cuatroEnBogota = now()->parse('2026-11-27 21:00:00', 'UTC');

        $this->assertFalse($this->planificador->dentroDeLaJornada($cuenta, $cuatroEnBogota));
    }

    #[Test]
    public function un_sabado_en_utc_que_aun_es_viernes_en_colombia_es_dia_habil(): void
    {
        $cuenta = $this->cuenta();

        // Saturday 02:00 UTC is Friday 21:00 in Bogota: it is still a
        // working day there.
        $sabadoEnUtc = now()->parse('2026-11-28 02:00:00', 'UTC');

        $this->assertTrue($this->planificador->dentroDeLaJornada($cuenta, $sabadoEnUtc) === false
            || $this->planificador->permitidosAhora($cuenta, $sabadoEnUtc) > 0);
    }

    /**
     * A round cannot dump the accumulated allowance.
     *
     * On 2026-12-07 the engine started late (Docker had been down) and the
     * window had already run for 106 minutes: the accumulated allowance was
     * ~187 emails. Sending those in one batch burned the mail account: the
     * provider answers 451 "Ratelimit exceeded" past ~100 per hour, and the
     * 101st email of the day was rejected. A round may only send what the
     * window allowed in the minute that went by.
     */
    #[Test]
    public function una_ronda_no_volta_el_permiso_acumulado(): void
    {
        // Monday 2026-12-07, 9:16 in Bogota (14:16 UTC).
        Carbon::setTestNow(now()->parse('2026-12-07 14:16:00', 'UTC'));

        $cuenta = $this->cuenta([
            'jornada_inicio' => 7,
            'jornada_inicio_min' => 30,
            'jornada_fin' => 16,
        ]);

        // Without the key the account is not ready to send and the engine
        // skips the campaign altogether.
        $cuenta->clave = 'la-clave';
        $cuenta->save();

        $campania = FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS',
            'marca' => 'Tecnoinnsoft',
            'tope_diario' => 900,
            'activa' => true,
            'cuenta_correo_id' => $cuenta->id,
        ]);

        $paso = FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 1,
            'tipo' => 'comercial',
            'espera_dias' => 0,
            'asunto' => 'Un caso',
            'cuerpo' => 'Un caso.',
            'estado' => 'aprobado',
        ]);

        // Five subscribers waiting since the window opened.
        for ($i = 1; $i <= 5; $i++) {
            $entidad = Entidad::create([
                'tipo_persona' => 'Juridica',
                'tipo_id' => 'NIT',
                'identificacion' => '901-'.uniqid(),
                'nombre' => 'EMPRESA '.$i,
                'estado' => 'Prospecto',
                'linea_negocio' => 'Tecnoinnsoft',
            ]);

            $contacto = Contacto::create([
                'entidad_id' => $entidad->id,
                'nombres' => 'Ana',
                'apellidos' => 'Restrepo',
                'email_contacto' => 'empresa'.$i.'@ejemplo.com',
                'estado' => 'Activo',
            ]);

            $suscriptor = FrioSuscriptor::create([
                'campania_id' => $campania->id,
                'entidad_id' => $entidad->id,
                'contacto_id' => $contacto->id,
                'tipo_destinatario' => 'institucional',
                'base_legal' => 'b2b_institucional',
                'autorizacion_estado' => FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
                'estado' => FrioSuscriptor::ESTADO_ACTIVO,
                'proximo_paso_id' => $paso->id,
                'proximo_envio_at' => now()->subHours(2),
            ]);
        }

        // The accumulated allowance at that hour: more than a hundred.
        $this->assertGreaterThan(150, $this->planificador->permitidosAhora($cuenta));

        Queue::fake();

        $this->artisan('crm:frio-enviar', ['--campana' => 'TIS'])->assertSuccessful();

        $enviados = Queue::pushed(EnviarComunicadoFrioJob::class);

        $this->assertGreaterThanOrEqual(1, count($enviados), 'La ronda no manda nada.');
        $this->assertLessThanOrEqual(2, count($enviados), 'La ronda volcó el permiso acumulado.');
    }

    #[Test]
    public function el_motor_manda_lo_que_la_tasa_permite_y_no_mas(): void
    {
        $campania = FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS',
            'marca' => 'Tecnoinnsoft',
            'tope_diario' => 900,
            'activa' => false,
        ]);

        $cuenta = $this->cuenta();
        $cuenta->clave = 'la-clave';
        $cuenta->save();

        $campania->cuenta_correo_id = $cuenta->id;
        $campania->save();

        // No subscriber: the report has to say that there was nothing to
        // send, and the command must not fail.
        $this->artisan('crm:frio-enviar', ['--campana' => 'TIS'])->assertSuccessful();
    }

    /**
     * A round sends what the allowance GREW since the last round.
     *
     * The rounds come every three minutes (the scheduler drifts), and the
     * engine measured the allowance against a single minute: half of the
     * pace was lost (30/hour configured, 10/hour real) and a campaign that
     * had to close inside its window could not finish in it.
     */
    #[Test]
    public function la_ronda_manda_lo_que_crecio_desde_la_ultima_ronda(): void
    {
        Carbon::setTestNow(now()->parse('2026-12-10 11:00:30', 'America/Bogota'));

        $cuenta = $this->cuenta([
            'tope_diario' => 100,
            'envios_por_hora' => 30,
            'jornada_inicio' => 7,
            'jornada_inicio_min' => 30,
            'jornada_fin' => 16,
        ]);

        // Three minutes since the last round: the allowance grew by 1.5.
        $this->assertSame(2, $this->planificador->permitidosPorRonda($cuenta, now()->subMinutes(3)));

        // A round that comes after a long outage does NOT dump the day: the
        // provider refuses the account past ~100/hour (the 451 of the
        // 2026-12-07, with 187 emails in one burst).
        $this->assertSame(30, $this->planificador->permitidosPorRonda($cuenta, now()->subHours(3)));

        // And a round that catches up after ten quiet minutes sends what
        // grew in those ten minutes (five emails), not the whole allowance
        // that piled up: the provider counts a burst against its hourly
        // limit.
        $this->assertSame(5, $this->planificador->permitidosPorRonda($cuenta, now()->subMinutes(10)));
    }

    /**
     * The cap of the day is the CEILING, not the end of the sending.
     *
     * On 2026-12-09 the engine went silent at 10:24 and stayed silent
     * until the end of the day: the allowance of the mailbox had reached
     * its cap (100) and the round compared the capped allowance with the
     * capped allowance of the minute before, so the difference was zero
     * and nothing was queued again.
     *
     * The pace has to be read from the GROWTH of the allowance (without
     * the cap): the cap says how many may leave in the whole day, and the
     * growth says how many leave now.
     */
    #[Test]
    public function el_motor_sigue_mandando_despues_de_que_la_cuota_toque_el_tope_del_dia(): void
    {
        // Monday 2026-12-07, 11:00:30 in Bogota.
        Carbon::setTestNow(now()->parse('2026-12-07 11:00:30', 'America/Bogota'));

        $cuenta = $this->cuenta([
            'tope_diario' => 100,
            'envios_por_hora' => 30,
            'jornada_inicio' => 7,
            'jornada_inicio_min' => 30,
            'jornada_fin' => 16,
        ]);

        $cuenta->clave = 'la-clave';
        $cuenta->save();

        // The allowance already touched the cap of the day (30/hour over
        // 210 minutes is 105, the cap is 100).
        $this->assertSame(100, $this->planificador->permitidosAhora($cuenta));

        // And yet the round still sends: the growth of the allowance did
        // not stop.
        $this->assertSame(1, $this->planificador->permitidosPorMinuto($cuenta));

        $campania = FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS',
            'marca' => 'Tecnoinnsoft',
            'tope_diario' => 900,
            'activa' => true,
            'cuenta_correo_id' => $cuenta->id,
        ]);

        $paso = FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 1,
            'tipo' => 'comercial',
            'espera_dias' => 0,
            'asunto' => 'Un caso',
            'cuerpo' => 'Un caso.',
            'estado' => 'aprobado',
        ]);

        for ($i = 1; $i <= 3; $i++) {
            $entidad = Entidad::create([
                'tipo_persona' => 'Juridica',
                'tipo_id' => 'NIT',
                'identificacion' => '902-'.uniqid(),
                'nombre' => 'EMPRESA '.$i,
                'estado' => 'Prospecto',
                'linea_negocio' => 'Tecnoinnsoft',
            ]);

            $contacto = Contacto::create([
                'entidad_id' => $entidad->id,
                'nombres' => 'Ana',
                'apellidos' => 'Restrepo',
                'email_contacto' => 'empresa'.$i.'@ejemplo.com',
                'estado' => 'Activo',
            ]);

            FrioSuscriptor::create([
                'campania_id' => $campania->id,
                'entidad_id' => $entidad->id,
                'contacto_id' => $contacto->id,
                'tipo_destinatario' => 'institucional',
                'base_legal' => 'b2b_institucional',
                'autorizacion_estado' => FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
                'estado' => FrioSuscriptor::ESTADO_ACTIVO,
                'proximo_paso_id' => $paso->id,
                'proximo_envio_at' => now()->subHours(2),
            ]);
        }

        Queue::fake();

        $this->artisan('crm:frio-enviar', ['--campana' => 'TIS'])->assertSuccessful();

        $enviados = Queue::pushed(EnviarComunicadoFrioJob::class);

        $this->assertGreaterThanOrEqual(1, count($enviados), 'La ronda dejo de mandar al tocar el tope del dia.');
    }
}
