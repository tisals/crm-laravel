<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\LatidoMotorFrio;
use App\Models\Contacto;
use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The pre-flight is the gate of a campaign: everything checked BEFORE
 * sending.
 *
 * The engine check was measuring the wrong thing: it looked at WHEN THE
 * LAST EMAIL WENT OUT and called that "the engine is alive". A campaign
 * that has not started yet has no recent email, so the gate said "the
 * engine is not running" with the engine perfectly alive: it would have
 * blocked the send of Monday.
 *
 * The proof that the engine is alive is the HEARTBEAT it leaves on every
 * round (it runs every minute), not the age of the last email.
 */
class PreflightFrioTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The listener of the account of mail: the check opens a connection to
     * the server of the SMTP, so the test needs one that accepts it.
     *
     * @var resource|null
     */
    private $servidor;

    protected function tearDown(): void
    {
        if (is_resource($this->servidor)) {
            fclose($this->servidor);
        }

        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * THE MONDAY SCENARIO: the campaign has not started yet, so the last
     * email is the one of the pilot (yesterday). The engine IS alive. The
     * gate has to let it pass.
     */
    #[Test]
    public function el_preflight_pasa_con_el_motor_vivo_aunque_el_ultimo_correo_sea_de_ayer(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 06:00:00'));

        $campania = $this->montarCampana();

        // The last email of the pilot: 27 hours ago.
        FrioEvento::create([
            'campania_id' => $campania->id,
            'evento' => FrioEvento::CORREO_ENVIADO,
            'ts' => now()->subHours(27),
        ]);

        // The engine gave signs of life a minute ago.
        Cache::put(LatidoMotorFrio::CLAVE, now()->getTimestamp(), 3600);

        $this->artisan('crm:frio-preflight', ['--campana' => 'TIS-200', '--omitir-publico' => true])
            ->expectsOutputToContain('El motor esta vivo')
            ->assertSuccessful();
    }

    /**
     * The gate reads the hour of the last email the way the app writes it.
     *
     * The `ts` is stored with the local hour of Bogota and the connection
     * reads it as UTC: the five hours of the difference turned an email
     * sent five minutes ago into one sent five hours ago, and the gate
     * said "NO mandes la campana" while the engine was sending.
     */
    #[Test]
    public function el_preflight_no_da_el_envio_por_antiguo_por_la_zona_horaria(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00'));

        $campania = $this->montarCampana();

        // Another one waiting: the engine does not send twice to the same
        // person on the same day, so the one that received the email five
        // minutes ago is out of the pool.
        $this->suscriptor($campania, 'contacto2@empresa.com');

        // The email went out five minutes ago.
        FrioEvento::create([
            'campania_id' => $campania->id,
            'suscriptor_id' => $campania->suscriptores()->first()->id,
            'evento' => FrioEvento::CORREO_ENVIADO,
            'ts' => now()->subMinutes(5),
        ]);

        Cache::put(LatidoMotorFrio::CLAVE, now()->getTimestamp(), 3600);

        $this->artisan('crm:frio-preflight', ['--campana' => 'TIS-200', '--omitir-publico' => true])
            ->expectsOutputToContain('La campana esta enviando')
            ->assertSuccessful();
    }

    /**
     * Without a heartbeat there is no proof of anything: the engine may be
     * dead and nobody would know.
     */
    #[Test]
    public function el_preflight_falla_sin_latido_del_motor(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 06:00:00'));

        $this->montarCampana();

        Cache::forget(LatidoMotorFrio::CLAVE);

        $this->artisan('crm:frio-preflight', ['--campana' => 'TIS-200', '--omitir-publico' => true])
            ->expectsOutputToContain('El motor no ha dado ninguna señal de vida')
            ->assertFailed();
    }

    /**
     * A heartbeat from a long time ago is a heartbeat of an engine that
     * stopped.
     */
    #[Test]
    public function el_preflight_falla_con_el_latido_viejo(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 06:00:00'));

        $this->montarCampana();

        Cache::put(LatidoMotorFrio::CLAVE, now()->subMinutes(30)->getTimestamp(), 3600);

        $this->artisan('crm:frio-preflight', ['--campana' => 'TIS-200', '--omitir-publico' => true])
            ->expectsOutputToContain('El motor no da señales de vida desde hace 30 minutos')
            ->assertFailed();
    }

    /**
     * The engine leaves its mark on every round: that is what the gate
     * reads.
     */
    #[Test]
    public function el_motor_deja_latido_al_correr(): void
    {
        Cache::forget(LatidoMotorFrio::CLAVE);

        $this->artisan('crm:frio-enviar')->assertSuccessful();

        $this->assertNotNull(
            Cache::get(LatidoMotorFrio::CLAVE),
            'El motor tiene que dejar su latido: es la unica prueba de que esta vivo.',
        );
    }

    /**
     * A simulation is not a round of the engine: it must not pass for one.
     */
    #[Test]
    public function una_simulacion_no_deja_latido(): void
    {
        Cache::forget(LatidoMotorFrio::CLAVE);

        $this->artisan('crm:frio-enviar', ['--simular' => true])->assertSuccessful();

        $this->assertNull(
            Cache::get(LatidoMotorFrio::CLAVE),
            'Una simulacion no es una ronda del motor: no puede hacer pasar por vivo al motor.',
        );
    }

    /**
     * Inside the window, with somebody to send to, the campaign HAS to be
     * sending: if it is not, the engine is not doing its job.
     */
    #[Test]
    public function el_preflight_exige_un_envio_reciente_cuando_la_campana_deberia_estar_enviando(): void
    {
        // Monday 7th of December, 8:00 of Bogota: a business day, inside
        // the window of the account (7:30-16:00).
        Carbon::setTestNow(Carbon::parse('2026-12-07 08:00:00'));

        $this->montarCampana();

        Cache::put(LatidoMotorFrio::CLAVE, now()->getTimestamp(), 3600);

        $this->artisan('crm:frio-preflight', ['--campana' => 'TIS-200', '--omitir-publico' => true])
            ->expectsOutputToContain('deberia estar enviando')
            ->assertFailed();
    }

    /**
     * And when it IS sending, the gate passes.
     */
    #[Test]
    public function el_preflight_pasa_durante_la_jornada_cuando_si_se_esta_enviando(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 08:00:00'));

        $campania = $this->montarCampana();

        // The first company already received one today, and a company does
        // not get two emails the same day: the engine leaves it out.
        $primera = FrioSuscriptor::where('campania_id', $campania->id)->firstOrFail();

        // Another company that has NOT received an email today: there is
        // still somebody to write to, so the campaign has to be sending.
        $this->suscriptor($campania, 'otra@empresa.com');

        FrioEvento::create([
            'campania_id' => $campania->id,
            'suscriptor_id' => $primera->id,
            'evento' => FrioEvento::CORREO_ENVIADO,
            'ts' => now()->subMinutes(2),
        ]);

        Cache::put(LatidoMotorFrio::CLAVE, now()->getTimestamp(), 3600);

        $this->artisan('crm:frio-preflight', ['--campana' => 'TIS-200', '--omitir-publico' => true])
            ->expectsOutputToContain('La campana esta enviando')
            ->assertSuccessful();
    }

    /**
     * A campaign with everything it needs.
     */
    private function montarCampana(): FrioCampania
    {
        $cuenta = new FrioCuentaCorreo([
            'nombre' => 'contacto tecnoinnsoft',
            'host' => '127.0.0.1',
            'puerto' => $this->puertoSmtpLocal(),
            'usuario' => 'contacto@tecnoinnsoft.com',
            'remitente_email' => 'contacto@tecnoinnsoft.com',
            'remitente_nombre' => 'Equipo TIS',
            'activa' => true,
            'tope_diario' => 900,
            'jornada_inicio' => 7,
            'jornada_inicio_min' => 30,
            'jornada_fin' => 16,
            'jornada_fin_min' => 0,
        ]);

        // The mutator encrypts it: the account has to be able to read its
        // own password back.
        $cuenta->clave = 'secreto';
        $cuenta->save();

        $campania = FrioCampania::create([
            'nombre' => 'TIS - Diagnostico digital SG-SST',
            'codigo' => 'TIS-200',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'tope_diario' => 900,
            'activa' => true,
            'cuenta_correo_id' => $cuenta->id,
            'diagnostico_url' => 'https://tecnoinnsoft.com/test-madurez-digital/',
            'boletin_url' => 'https://tecnoinnsoft.com/blog/',
        ]);

        FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 1,
            'tipo' => FrioPaso::TIPO_COMERCIAL,
            'espera_dias' => 0,
            'asunto' => 'Hola',
            'cuerpo' => 'Cuerpo.',
            'estado' => FrioPaso::ESTADO_APROBADO,
            'activo' => true,
        ]);

        $this->suscriptor($campania, 'contacto@empresa.com');

        return $campania;
    }

    /**
     * A subscriber with its own company and its own address.
     */
    private function suscriptor(FrioCampania $campania, string $email): FrioSuscriptor
    {
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'nombre' => 'EMPRESA '.uniqid(),
            'estado' => 'Prospecto',
        ]);

        $contacto = Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Ana',
            'apellidos' => 'Ruiz',
            'email_contacto' => $email,
            'estado' => 'Activo',
        ]);

        return FrioSuscriptor::create([
            'campania_id' => $campania->id,
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'tipo_destinatario' => 'institucional',
            'base_legal' => 'b2b_institucional',
            'autorizacion_estado' => FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
            'estado' => FrioSuscriptor::ESTADO_ACTIVO,
            'proximo_envio_at' => now()->subMinute(),
        ]);
    }

    /**
     * A local port that accepts connections: the check of the account of
     * mail opens one to the server of the SMTP.
     */
    private function puertoSmtpLocal(): int
    {
        $this->servidor = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        $nombre = (string) stream_socket_get_name($this->servidor, false);

        return (int) substr($nombre, strrpos($nombre, ':') + 1);
    }
}
