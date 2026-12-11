<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\ReparadorEstadoFrioService;
use App\Models\Entidad;
use App\Models\Permiso;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\CRM\Models\Contacto;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The repair of the subscribers whose sequence stopped half-way.
 *
 * The sending job sends the email, records the event and THEN advances the
 * step. If it dies between those two things (a worker with a stale code,
 * an outage, a timeout) the email went out and the subscriber stayed in
 * the old step: the engine finds it due and sends the SAME email again,
 * one day later, to a person who already got it.
 *
 * On 2026-12-10 that left 90 subscribers of TIS-200 a medias (the worker
 * had the code of before the plan and died in the advance).
 */
class ReparadorEstadoTest extends TestCase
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

    private function pasos(FrioCampania $campania): array
    {
        $pasos = [];

        foreach ([2 => 'La primera vez', 3 => 'La segunda vez', 4 => 'La tercera vez'] as $orden => $asunto) {
            $pasos[$orden] = FrioPaso::create([
                'campania_id' => $campania->id,
                'orden' => $orden,
                'tipo' => 'comercial',
                'espera_dias' => 0,
                'asunto' => $asunto,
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
        ]);
    }

    /**
     * The subscriber whose email went out but whose step did not advance
     * goes to the NEXT step: without the repair the engine finds it due and
     * sends the same email again.
     */
    #[Test]
    public function repara_el_suscriptor_que_quedo_a_medias(): void
    {
        $token = $this->authenticate();
        $campania = $this->campania();
        $pasos = $this->pasos($campania);

        $suscriptor = $this->suscriptor($campania, $pasos[2], 'MEDIA S.A.S.', '900333444-5');

        // The state BEFORE the send: the first email went out and the
        // subscriber waits for the second.
        $suscriptor->paso_actual_id = $pasos[2]->id;
        $suscriptor->proximo_paso_id = $pasos[3]->id;
        $suscriptor->envios_total = 1;
        $suscriptor->save();

        // The email of the SECOND step went out, but the job died before
        // advancing the state: the signature of the crash.
        FrioEvento::create([
            'campania_id' => $campania->id,
            'suscriptor_id' => $suscriptor->id,
            'paso_id' => $pasos[3]->id,
            'evento' => FrioEvento::CORREO_ENVIADO,
            'ts' => now()->subMinutes(30),
        ]);

        $reparados = app(ReparadorEstadoFrioService::class)->reparar($campania);

        $this->assertContains($suscriptor->id, $reparados, 'El suscriptor a medias tiene que repararse');

        $suscriptor->refresh();

        $this->assertSame($pasos[3]->id, $suscriptor->paso_actual_id, 'El paso actual es el que salio');
        $this->assertSame($pasos[4]->id, $suscriptor->proximo_paso_id, 'El siguiente paso es el que toca');
        $this->assertSame(2, (int) $suscriptor->envios_total, 'El conteo de envios sube con el envio perdido');
        $this->assertNotNull($suscriptor->proximo_envio_at, 'El siguiente paso queda fechado');
    }

    /**
     * A job that is still running (its event is seconds old) is NOT
     * touched: the repair and the job would advance the same subscriber
     * twice and the sequence would skip a step.
     */
    #[Test]
    public function no_toca_a_quien_ainda_esta_en_vuelo(): void
    {
        $token = $this->authenticate();
        $campania = $this->campania();
        $pasos = $this->pasos($campania);

        $suscriptor = $this->suscriptor($campania, $pasos[2], 'EN VUELO S.A.S.', '900333555-6');

        $suscriptor->paso_actual_id = $pasos[2]->id;
        $suscriptor->proximo_paso_id = $pasos[3]->id;
        $suscriptor->save();

        FrioEvento::create([
            'campania_id' => $campania->id,
            'suscriptor_id' => $suscriptor->id,
            'paso_id' => $pasos[3]->id,
            'evento' => FrioEvento::CORREO_ENVIADO,
            'ts' => now(),
        ]);

        $reparados = app(ReparadorEstadoFrioService::class)->reparar($campania);

        $this->assertNotContains($suscriptor->id, $reparados, 'Un job en vuelo no se repara');
        $this->assertSame($pasos[2]->id, $suscriptor->fresh()->paso_actual_id, 'El estado sigue como estaba');
    }

    /**
     * A subscriber whose sequence is in order is not touched at all.
     */
    #[Test]
    public function no_toca_a_quien_va_al_dia(): void
    {
        $token = $this->authenticate();
        $campania = $this->campania();
        $pasos = $this->pasos($campania);

        $suscriptor = $this->suscriptor($campania, $pasos[2], 'AL DIA S.A.S.', '900333666-7');

        $suscriptor->paso_actual_id = $pasos[2]->id;
        $suscriptor->proximo_paso_id = $pasos[3]->id;
        $suscriptor->save();

        FrioEvento::create([
            'campania_id' => $campania->id,
            'suscriptor_id' => $suscriptor->id,
            'paso_id' => $pasos[2]->id,
            'evento' => FrioEvento::CORREO_ENVIADO,
            'ts' => now()->subMinutes(30),
        ]);

        $reparados = app(ReparadorEstadoFrioService::class)->reparar($campania);

        $this->assertNotContains($suscriptor->id, $reparados, 'Quien va al dia no se repara');
        $this->assertSame($pasos[2]->id, $suscriptor->fresh()->paso_actual_id);
    }
}
