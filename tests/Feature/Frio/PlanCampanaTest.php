<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\PlanCampanaService;
use App\Frio\Services\ProyeccionEnviosService;
use App\Models\Entidad;
use App\Models\Permiso;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\CRM\Models\Contacto;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The sending plan of a campaign: how fast its steps go out.
 *
 * A campaign carries its own rhythm: the days BETWEEN its steps, counted in
 * working days (the weekend never counts, never delays). A pilot needs to
 * close in days instead of weeks, and the wait lived in each step, so the
 * campaign could not be accelerated without rewriting its sequence.
 *
 * The plan is anchored in the FIRST step that still has people waiting:
 * from there the ladder goes one working day at a time. With a plan that
 * starts on Thursday the 10th, the steps leave on the 10th, the 11th and
 * the 14th (the weekend is skipped, not counted).
 */
class PlanCampanaTest extends TestCase
{
    use RefreshDatabase;

    private function authenticate(): string
    {
        $rol = Rol::create(['nombre' => 'Admin', 'estado' => 'Activo']);
        Permiso::create(['rol_id' => $rol->id, 'vista' => '*']);

        $usuario = Usuario::create([
            'nombre' => 'Admin User',
            'email' => 'admin@test.com',
            'password_hash' => bcrypt('password123'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        return $usuario->createToken('test-token')->plainTextToken;
    }

    private function campania(): FrioCampania
    {
        return FrioCampania::create([
            'nombre' => 'TIS - Diagnostico digital SG-SST',
            'codigo' => 'TIS',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'objetivo' => 'Que la empresa se registre al diagnostico.',
            'tope_diario' => 900,
            'activa' => false,
        ]);
    }

    /**
     * The campaign of the pilot: three commercial steps with the waits it
     * had before the plan (0, 5 and 7 days).
     */
    private function pasos(FrioCampania $campania): array
    {
        $defs = [
            ['orden' => 3, 'espera_dias' => 5, 'asunto' => 'La ultima vez'],
            ['orden' => 4, 'espera_dias' => 7, 'asunto' => 'Si me lo preguntara'],
            ['orden' => 5, 'espera_dias' => 9, 'asunto' => 'Esto ya lo miro'],
        ];

        $pasos = [];
        foreach ($defs as $def) {
            $pasos[$def['orden']] = FrioPaso::create([
                'campania_id' => $campania->id,
                'orden' => $def['orden'],
                'tipo' => 'comercial',
                'espera_dias' => $def['espera_dias'],
                'asunto' => $def['asunto'],
                'cuerpo' => 'El cuerpo.',
                'estado' => 'aprobado',
            ]);
        }

        return $pasos;
    }

    private function suscriptor(FrioCampania $campania, FrioPaso $paso, string $nombre, string $nit): FrioSuscriptor
    {
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => $nit,
            'nombre' => $nombre,
            'estado' => 'Prospecto',
            'linea_negocio' => 'Tecnoinnsoft',
        ]);

        $contacto = Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Contacto',
            'apellidos' => $nit,
            'email_contacto' => strtolower(str_replace(' ', '', $nombre)).'@ejemplo.com',
            'estado' => 'Activo',
        ]);

        return FrioSuscriptor::create([
            'campania_id' => $campania->id,
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'estado' => FrioSuscriptor::ESTADO_ACTIVO,
            'tipo_destinatario' => 'institucional',
            'base_legal' => 'b2b_institucional',
            'autorizacion_estado' => FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
            'proximo_paso_id' => $paso->id,
            'proximo_envio_at' => now()->addDays(30),
        ]);
    }

    /**
     * The ladder: from the anchor, one working day per step.
     *
     * Thursday the 10th, then Friday the 11th, then Monday the 14th: the
     * weekend is skipped and it does not count as a day of wait.
     */
    #[Test]
    public function el_plan_da_la_escalera_de_fechas(): void
    {
        $token = $this->authenticate();
        $campania = $this->campania();
        $pasos = $this->pasos($campania);

        // Someone waiting for the first step of the ladder and someone for
        // the second: the anchor is the first step that has people.
        $this->suscriptor($campania, $pasos[3], 'PRIMERA S.A.S.', '900111222-1');
        $this->suscriptor($campania, $pasos[4], 'SEGUNDA S.A.S.', '900111333-2');

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/v1/frio/campanias/'.$campania->id.'/plan', [
                'cada' => 1,
                'inicio' => '2026-12-10',
            ])
            ->assertStatus(200);

        $escalera = collect($response->json('data.escalera'))->keyBy('orden');

        $this->assertSame('2026-12-10', $escalera[3]['fecha']);
        $this->assertSame('2026-12-11', $escalera[4]['fecha']);
        // The weekend is skipped, not counted: the 14th, not the 12th.
        $this->assertSame('2026-12-14', $escalera[5]['fecha']);

        $this->assertSame(1, $campania->fresh()->intervalo_dias);
        $this->assertSame('2026-12-10', $campania->fresh()->plan_fecha_inicio->format('Y-m-d'));
        $this->assertSame(3, $campania->fresh()->plan_orden_inicio);
    }

    /**
     * The people waiting are reprogrammed with the ladder.
     *
     * Without this the plan would be a note in the database: the pending
     * dates were already written (15-dic and 17-dic) and the engine would
     * keep waiting for them.
     */
    #[Test]
    public function al_activar_el_plan_los_pendientes_se_reprograman(): void
    {
        $token = $this->authenticate();
        $campania = $this->campania();
        $pasos = $this->pasos($campania);

        $primero = $this->suscriptor($campania, $pasos[3], 'PRIMERA S.A.S.', '900111222-1');
        $segundo = $this->suscriptor($campania, $pasos[4], 'SEGUNDA S.A.S.', '900111333-2');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/v1/frio/campanias/'.$campania->id.'/plan', [
                'cada' => 1,
                'inicio' => '2026-12-10',
            ])
            ->assertStatus(200);

        $this->assertSame('2026-12-10 00:00:00', $primero->fresh()->proximo_envio_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-11 00:00:00', $segundo->fresh()->proximo_envio_at->format('Y-m-d H:i:s'));
    }

    /**
     * The engine asks the plan BEFORE the wait of the step.
     *
     * This is the contract the sending job uses to date the next step: with
     * a plan active the ladder wins; without it, the wait of the step
     * (the way it always worked).
     */
    #[Test]
    public function el_motor_pregunta_el_plan_antes_del_espera_del_paso(): void
    {
        $campania = $this->campania();
        $pasos = $this->pasos($campania);

        $servicio = app(PlanCampanaService::class);

        // Without a plan the wait of the step is what counts.
        $this->assertNull($servicio->fechaDelPasoEnPlan($campania, $pasos[3]));

        $servicio->activar($campania, 1, \Carbon\Carbon::parse('2026-12-10'), 3);

        $this->assertSame(
            '2026-12-11 00:00:00',
            $servicio->fechaDelPasoEnPlan($campania->fresh(), $pasos[4])->format('Y-m-d H:i:s')
        );
        $this->assertSame(
            '2026-12-10 00:00:00',
            $servicio->fechaDelPasoEnPlan($campania->fresh(), $pasos[3])->format('Y-m-d H:i:s')
        );
    }

    /**
     * Without a plan the wait of each step is what counts, again.
     */
    #[Test]
    public function desactivar_el_plan_devuelve_el_ritmo_de_los_pasos(): void
    {
        $token = $this->authenticate();
        $campania = $this->campania();
        $pasos = $this->pasos($campania);

        $suscriptor = $this->suscriptor($campania, $pasos[3], 'PRIMERA S.A.S.', '900111222-1');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/v1/frio/campanias/'.$campania->id.'/plan', [
                'cada' => 1,
                'inicio' => '2026-12-10',
            ])
            ->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/v1/frio/campanias/'.$campania->id.'/plan', [
                'cada' => null,
            ])
            ->assertStatus(200);

        $campania = $campania->fresh();

        $this->assertNull($campania->intervalo_dias);
        $this->assertNull($campania->plan_fecha_inicio);
        $this->assertNull($campania->plan_orden_inicio);
    }

    /**
     * The detail of the campaign carries the plan, so the screen can show
     * the ladder without asking for it again.
     */
    #[Test]
    public function el_detalle_de_la_campana_trae_el_plan(): void
    {
        $token = $this->authenticate();
        $campania = $this->campania();
        $this->pasos($campania);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/v1/frio/campanias/'.$campania->id.'/plan', [
                'cada' => 1,
                'inicio' => '2026-12-10',
            ])
            ->assertStatus(200);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/frio/campanias/'.$campania->id)
            ->assertStatus(200);

        $this->assertSame(1, $response->json('data.plan.intervalo_dias'));
        $this->assertSame('2026-12-10', $response->json('data.plan.fecha_inicio'));
        $this->assertCount(3, $response->json('data.plan.escalera'));
    }

    /**
     * The volume of a day is the FLOW, not only what is waiting right now.
     *
     * The one that receives the second email today is waiting for the third
     * one tomorrow: if the tool counts only the pending of each step it
     * says "105 tomorrow" when 198 go out, and that number is the one that
     * has to fit in the daily budget of the mailboxes.
     */
    #[Test]
    public function la_proyeccion_dice_el_volumen_de_cada_dia(): void
    {
        $campania = $this->campania();
        $pasos = $this->pasos($campania);

        $this->suscriptor($campania, $pasos[3], 'PRIMERA S.A.S.', '900111222-1');
        $this->suscriptor($campania, $pasos[4], 'SEGUNDA S.A.S.', '900111333-2');

        app(PlanCampanaService::class)->activar($campania, 1, \Carbon\Carbon::parse('2026-12-10'), 3);

        $dias = app(ProyeccionEnviosService::class)->proyectar($campania->fresh());

        $this->assertCount(3, $dias);

        // The 10th: the one that waits for the first step of the ladder.
        $this->assertSame('2026-12-10', $dias[0]['fecha']);
        $this->assertSame(1, $dias[0]['personas']);

        // The 11th: the one that waits for the second step AND the one that
        // advanced on the 10th.
        $this->assertSame('2026-12-11', $dias[1]['fecha']);
        $this->assertSame(2, $dias[1]['personas']);

        // The 14th: both of them wait for the third step.
        $this->assertSame('2026-12-14', $dias[2]['fecha']);
        $this->assertSame(2, $dias[2]['personas']);
    }
}
