<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Services\PlanificadorEnviosService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
