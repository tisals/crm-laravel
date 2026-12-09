<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\PlanificadorEnviosService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The plan of the campaigns: groups, the daily cap per account and the
 * rotation of the accounts.
 */
class PlanificadorEnviosTest extends TestCase
{
    use RefreshDatabase;

    private PlanificadorEnviosService $planificador;

    protected function setUp(): void
    {
        parent::setUp();

        $this->planificador = app(PlanificadorEnviosService::class);
    }

    private function cuenta(int $rotacion = 0): FrioCuentaCorreo
    {
        return FrioCuentaCorreo::create([
            'nombre' => 'Cuenta '.$rotacion,
            'host' => 'smtp.hostinger.com',
            'puerto' => 465,
            'usuario' => 'contacto'.$rotacion.'@tecnoinnsoft.com',
            'clave_cifrada' => 'x',
            'remitente_email' => 'contacto'.$rotacion.'@tecnoinnsoft.com',
            'rotacion' => $rotacion,
            'tope_diario' => 900,
        ]);
    }

    public function test_las_cuentas_alternan_por_dia_habil(): void
    {
        $primera = $this->cuenta(0);
        $segunda = $this->cuenta(1);

        // 2026-11-27 is a Friday; the next working day is Monday.
        $viernes = now()->parse('2026-11-27 00:00:00', 'America/Bogota');

        // Exactly one of them sends each day, and the other one the next
        // WORKING day (which one depends on the day of the rotation).
        $primeraManda = $this->planificador->laCuentaMandaHoy($primera, 2, $viernes);
        $segundaManda = $this->planificador->laCuentaMandaHoy($segunda, 2, $viernes);

        $this->assertNotSame($primeraManda, $segundaManda);

        $lunes = now()->parse('2026-11-30 00:00:00', 'America/Bogota');

        $this->assertNotSame(
            $primeraManda,
            $this->planificador->laCuentaMandaHoy($primera, 2, $lunes),
        );

        // The weekend does not move the rotation: on Saturday the same
        // account has its slot (and nothing is sent anyway, because it is
        // not a working day).
        $sabado = now()->parse('2026-11-28 00:00:00', 'America/Bogota');

        $this->assertSame(
            $primeraManda,
            $this->planificador->laCuentaMandaHoy($primera, 2, $sabado),
        );
    }

    public function test_con_una_sola_cuenta_manda_todos_los_dias(): void
    {
        $cuenta = $this->cuenta(0);

        $this->assertTrue($this->planificador->laCuentaMandaHoy($cuenta, 1, now()));
    }

    public function test_la_cuota_se_cuenta_por_cuenta_y_dia(): void
    {
        $cuenta = $this->cuenta(0);

        $this->assertSame(0, $this->planificador->cuotaUsada($cuenta));

        $this->planificador->contarEnvio($cuenta);
        $this->planificador->contarEnvio($cuenta);

        $this->assertSame(2, $this->planificador->cuotaUsada($cuenta));

        // The quota of yesterday is a different day.
        $this->assertSame(0, $this->planificador->cuotaUsada($cuenta, now()->subDay()));
    }

    public function test_los_grupos_se_llenan_al_tamano_pedido_y_el_primer_paso_venece_el_dia_del_grupo(): void
    {
        $campania = FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS',
            'tope_diario' => 900,
        ]);

        // The first step of the sequence: day 2 of the group.
        \App\Frio\Models\FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 1,
            'tipo' => 'comercial',
            'espera_dias' => 2,
            'asunto' => 'Hola',
            'cuerpo' => 'Cuerpo',
        ]);

        for ($i = 0; $i < 5; $i++) {
            $entidad = \App\Models\Entidad::create([
                'tipo_persona' => 'Juridica',
                'tipo_id' => 'NIT',
                'identificacion' => '90000000'.$i,
                'nombre' => 'EMPRESA '.$i,
                'estado' => 'Prospecto',
            ]);

            $contacto = \Modules\CRM\Models\Contacto::create([
                'entidad_id' => $entidad->id,
                'nombres' => 'Contacto',
                'email_contacto' => 'contacto'.$i.'@empresa.com',
                'estado' => 'Activo',
            ]);

            FrioSuscriptor::create([
                'campania_id' => $campania->id,
                'entidad_id' => $entidad->id,
                'contacto_id' => $contacto->id,
                'tipo_destinatario' => 'institucional',
                'base_legal' => 'b2b_institucional',
                'autorizacion_estado' => 'no_requerida',
                'estado' => 'activo',
                'proximo_paso_id' => null,
            ]);
        }

        $inicio = now()->parse('2026-11-27 00:00:00', 'America/Bogota'); // a Friday

        $grupos = $this->planificador->crearGrupos($campania, 2, $inicio);

        $this->assertCount(3, $grupos);
        $this->assertSame([1 => 2, 2 => 2, 3 => 1], $grupos);

        // The subscribers of the first group get their first step on the
        // day the group starts plus the wait of the step, counted in
        // WORKING days: Friday + 2 working days is Tuesday, not Sunday.
        $suscriptor = FrioSuscriptor::where('campania_id', $campania->id)->whereNotNull('grupo_id')->first();

        $this->assertNotNull($suscriptor->grupo_id);
        $this->assertEquals(
            now()->parse('2026-12-01 00:00:00', 'America/Bogota'),
            $suscriptor->proximo_envio_at?->setTimezone('America/Bogota')->startOfDay(),
        );
    }

    public function test_solo_hay_dos_grupos_en_vuelo_y_el_resto_espera(): void
    {
        $campania = FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS',
            'tope_diario' => 900,
        ]);

        \App\Frio\Models\FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 1,
            'tipo' => 'comercial',
            'espera_dias' => 0,
            'asunto' => 'Hola',
            'cuerpo' => 'Cuerpo',
        ]);

        // 50 subscribers: with a group of 10 and two groups in flight, only
        // 20 enter the sequence; the other 30 wait for a free slot.
        for ($i = 0; $i < 50; $i++) {
            $entidad = \App\Models\Entidad::create([
                'tipo_persona' => 'Juridica',
                'tipo_id' => 'NIT',
                'identificacion' => '91000000'.$i,
                'nombre' => 'EMPRESA '.$i,
                'estado' => 'Prospecto',
            ]);

            $contacto = \Modules\CRM\Models\Contacto::create([
                'entidad_id' => $entidad->id,
                'nombres' => 'Contacto',
                'email_contacto' => 'contacto'.$i.'@empresa.com',
                'estado' => 'Activo',
            ]);

            FrioSuscriptor::create([
                'campania_id' => $campania->id,
                'entidad_id' => $entidad->id,
                'contacto_id' => $contacto->id,
                'tipo_destinatario' => 'institucional',
                'base_legal' => 'b2b_institucional',
                'autorizacion_estado' => 'no_requerida',
                'estado' => 'activo',
                'proximo_paso_id' => null,
            ]);
        }

        $grupos = $this->planificador->mantenerGrupos($campania, 2, 10);

        // Only the two groups in flight exist.
        $this->assertCount(2, $grupos);
        $this->assertSame(2, \App\Frio\Models\FrioGrupo::where('campania_id', $campania->id)->count());

        // 20 subscribers entered the sequence; the other 30 wait.
        $this->assertSame(20, FrioSuscriptor::where('campania_id', $campania->id)->whereNotNull('grupo_id')->count());
        $this->assertSame(30, FrioSuscriptor::where('campania_id', $campania->id)->whereNull('grupo_id')->count());

        // A second call does NOT open more groups: the two slots are busy.
        $this->planificador->mantenerGrupos($campania, 2, 10);

        $this->assertSame(2, \App\Frio\Models\FrioGrupo::where('campania_id', $campania->id)->count());
    }

    public function test_el_permiso_pendiente_no_frena_la_secuencia_pero_la_baja_si(): void
    {
        $campania = FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS',
            'tope_diario' => 900,
        ]);

        // Paso 1: el que pide el permiso (persona natural).
        $autorizacion = \App\Frio\Models\FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 1,
            'tipo' => 'autorizacion',
            'espera_dias' => 0,
            'asunto' => 'Un permiso que le pido',
            'cuerpo' => 'Cuerpo',
        ]);

        // Paso 2: el comercial (ya con permiso).
        $comercial = \App\Frio\Models\FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 2,
            'tipo' => 'comercial',
            'espera_dias' => 2,
            'asunto' => 'Hola',
            'cuerpo' => 'Cuerpo',
        ]);

        $esperando = $this->suscriptor($campania, 'esperando@correo.com', FrioSuscriptor::AUTORIZACION_PENDIENTE, $autorizacion->id);

        // The same person, but already past the permission step.
        $autorizado = $this->suscriptor($campania, 'autorizado@empresa.com', FrioSuscriptor::AUTORIZACION_AUTORIZADO, $comercial->id);

        // Asked and did not answer: the negative option (2026-11-28) says
        // the sequence does NOT stop waiting for an answer.
        $sinRespuesta = $this->suscriptor($campania, 'sinrespuesta@correo.com', FrioSuscriptor::AUTORIZACION_PENDIENTE, $comercial->id);

        // Unsubscribed: nothing, ever again.
        $suprimido = $this->suscriptor($campania, 'suprimido@correo.com', FrioSuscriptor::AUTORIZACION_SUPRIMIDO, $comercial->id);
        $suprimido->estado = FrioSuscriptor::ESTADO_SUPRIMIDO;
        $suprimido->save();

        $ids = $this->planificador->elegibles($campania, 10)->pluck('id')->all();

        $this->assertContains($esperando->id, $ids, 'El que espera el permiso debe recibir el correo que lo pide.');
        $this->assertContains($autorizado->id, $ids);
        $this->assertContains($sinRespuesta->id, $ids, 'El silencio no frena la secuencia: la baja es la que la frena.');
        $this->assertNotContains($suprimido->id, $ids, 'El que se dio de baja no recibe nada mas.');
    }

    private function suscriptor(
        FrioCampania $campania,
        string $email,
        string $autorizacion,
        int $pasoId,
    ): FrioSuscriptor {
        $entidad = \App\Models\Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '92000000'.random_int(1000, 9999),
            'nombre' => 'EMPRESA '.$email,
            'estado' => 'Prospecto',
        ]);

        $contacto = \Modules\CRM\Models\Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Contacto',
            'email_contacto' => $email,
            'estado' => 'Activo',
        ]);

        return FrioSuscriptor::create([
            'campania_id' => $campania->id,
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'tipo_destinatario' => 'persona_natural',
            'base_legal' => 'persona_natural_registro_publico',
            'autorizacion_estado' => $autorizacion,
            'estado' => 'activo',
            'proximo_paso_id' => $pasoId,
            'proximo_envio_at' => now(),
        ]);
    }

    public function test_la_espera_de_un_paso_cuenta_dias_habiles_no_de_calendario(): void
    {
        $campania = FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS',
            'tope_diario' => 900,
        ]);

        // The step of day 0.
        $diaCero = \App\Frio\Models\FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 1,
            'tipo' => 'comercial',
            'espera_dias' => 0,
            'asunto' => 'Hola',
            'cuerpo' => 'Cuerpo',
        ]);

        // The step of day 2.
        $diaDos = \App\Frio\Models\FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 2,
            'tipo' => 'comercial',
            'espera_dias' => 2,
            'asunto' => 'Hola otra vez',
            'cuerpo' => 'Cuerpo',
        ]);

        $entidad = \App\Models\Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '930000001',
            'nombre' => 'EMPRESA UNO',
            'estado' => 'Prospecto',
        ]);

        $contacto = \Modules\CRM\Models\Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Contacto',
            'email_contacto' => 'contacto@empresa.com',
            'estado' => 'Activo',
        ]);

        $suscriptor = FrioSuscriptor::create([
            'campania_id' => $campania->id,
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'tipo_destinatario' => 'institucional',
            'base_legal' => 'b2b_institucional',
            'autorizacion_estado' => 'no_requerida',
            'estado' => 'activo',
            'proximo_paso_id' => $diaCero->id,
        ]);

        // 2026-11-27 is a Friday.

        // (a) The step that is PENDING is the one that dates the send: a
        // subscriber whose pending step is the day 0 one is due on the
        // group's day (not two days later).
        $viernes = now()->parse('2026-11-27 00:00:00', 'America/Bogota');

        $fecha = $this->planificador->fechaDelPaso($campania, $suscriptor, $viernes);

        $this->assertSame('2026-11-27', $fecha?->toDateString());

        // (b) The wait counts WORKING days: the step of day 2 falls on
        // Tuesday (Friday + 2 working days), not on Sunday.
        $suscriptor->proximo_paso_id = $diaDos->id;
        $suscriptor->save();

        $fecha = $this->planificador->fechaDelPaso($campania, $suscriptor, $viernes);

        $this->assertSame('2026-12-01', $fecha?->toDateString());
    }

    public function test_la_rotacion_no_se_desplaza_por_el_fin_de_semana(): void
    {
        // Friday and the following Monday are consecutive WORKING days, so
        // the rotation advances by one between them (not by three).
        $viernes = now()->parse('2026-11-27 00:00:00', 'America/Bogota');
        $lunes = now()->parse('2026-11-30 00:00:00', 'America/Bogota');

        $this->assertSame(
            $this->planificador->indiceDia($viernes) + 1,
            $this->planificador->indiceDia($lunes),
        );

        // And the same for a Saturday: it is not a working day, so it does
        // not advance the rotation at all.
        $sabado = now()->parse('2026-11-28 00:00:00', 'America/Bogota');

        $this->assertSame(
            $this->planificador->indiceDia($viernes),
            $this->planificador->indiceDia($sabado),
        );
    }

    public function test_un_grupo_sobrevive_nueve_dias_habiles_y_no_nueve_de_calendario(): void
    {
        $campania = FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS',
            'tope_diario' => 900,
        ]);

        \App\Frio\Models\FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 1,
            'tipo' => 'comercial',
            'espera_dias' => 0,
            'asunto' => 'Hola',
            'cuerpo' => 'Cuerpo',
        ]);

        // A group that started twelve calendar days ago is ten working days
        // old: it is finished, so there is room for a new one.
        \App\Frio\Models\FrioGrupo::create([
            'campania_id' => $campania->id,
            'numero' => 1,
            'inicio_at' => now()->startOfDay()->subDays(12),
            'estado' => 'activo',
        ]);

        // There has to be somebody waiting for a group.
        $this->suscriptor($campania, 'pendiente@empresa.com', FrioSuscriptor::AUTORIZACION_NO_REQUERIDA, 0);

        $grupos = $this->planificador->mantenerGrupos($campania, 2, 900);

        $this->assertCount(1, $grupos);
    }
}
