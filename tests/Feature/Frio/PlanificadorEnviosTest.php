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

    public function test_las_cuentas_alternan_por_dia(): void
    {
        $primera = $this->cuenta(0);
        $segunda = $this->cuenta(1);

        $hoy = now()->startOfDay();

        // Exactly one of them sends each day, and the other one the next
        // day (which one depends on the day of the rotation).
        $primeraManda = $this->planificador->laCuentaMandaHoy($primera, 2, $hoy);
        $segundaManda = $this->planificador->laCuentaMandaHoy($segunda, 2, $hoy);

        $this->assertNotSame($primeraManda, $segundaManda);

        $manana = $hoy->copy()->addDay();

        $this->assertNotSame(
            $primeraManda,
            $this->planificador->laCuentaMandaHoy($primera, 2, $manana),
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

        $inicio = now()->startOfDay();

        $grupos = $this->planificador->crearGrupos($campania, 2, $inicio);

        $this->assertCount(3, $grupos);
        $this->assertSame([1 => 2, 2 => 2, 3 => 1], $grupos);

        // The subscribers of the first group get their first step on the
        // day the group starts plus the wait of the step.
        $suscriptor = FrioSuscriptor::where('campania_id', $campania->id)->whereNotNull('grupo_id')->first();

        $this->assertNotNull($suscriptor->grupo_id);
        $this->assertEquals($inicio->copy()->addDays(2), $suscriptor->proximo_envio_at?->startOfDay());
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

    public function test_el_correo_de_autorizacion_le_llega_a_quien_lo_espera(): void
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

        // And one that is waiting for the permission but whose next step is
        // the commercial one: that one does not get anything yet.
        $this->suscriptor($campania, 'mal@correo.com', FrioSuscriptor::AUTORIZACION_PENDIENTE, $comercial->id);

        $elegibles = $this->planificador->elegibles($campania, 10);

        $ids = $elegibles->pluck('id')->all();

        $this->assertContains($esperando->id, $ids, 'El que espera el permiso debe recibir el correo que lo pide.');
        $this->assertContains($autorizado->id, $ids);
        $this->assertCount(2, $elegibles);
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
}
