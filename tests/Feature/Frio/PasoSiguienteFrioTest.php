<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\PlanificadorEnviosService;
use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\CRM\Models\Contacto;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The step of a subscriber.
 *
 * The sequence cannot be "the next order": a step that is off, or that
 * is not for this recipient, is jumped over. The pilot removed the
 * permission step because all its recipients are companies — but the
 * step stayed in the sequence with its order, and queuing it would send
 * a message that was already removed from the campaign.
 */
class PasoSiguienteFrioTest extends TestCase
{
    use RefreshDatabase;

    private function campania(): FrioCampania
    {
        $cuenta = FrioCuentaCorreo::create([
            'nombre' => 'contacto',
            'host' => 'smtp.hostinger.com',
            'puerto' => 465,
            'usuario' => 'contacto@tecnoinnsoft.com',
            'remitente_email' => 'contacto@tecnoinnsoft.com',
            'remitente_nombre' => 'Equipo TIS',
            'activa' => true,
            'tope_diario' => 900,
            'jornada_inicio' => 8,
            'jornada_fin' => 16,
        ]);

        $cuenta->clave = 'la-clave';
        $cuenta->save();

        return FrioCampania::create([
            'nombre' => 'TIS (piloto)',
            'codigo' => 'TIS-PILOTO',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'tope_diario' => 900,
            'activa' => true,
            'cuenta_correo_id' => $cuenta->id,
            'diagnostico_url' => 'https://tecnoinnsoft.com/test-madurez-digital/',
        ]);
    }

    private function paso(FrioCampania $campania, int $orden, string $tipo, bool $aprobado = true): FrioPaso
    {
        return FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => $orden,
            'tipo' => $tipo,
            'espera_dias' => 0,
            'asunto' => "Paso {$orden}",
            'cuerpo' => 'Cuerpo del paso.',
            'estado' => $aprobado ? FrioPaso::ESTADO_APROBADO : FrioPaso::ESTADO_BORRADOR,
            'activo' => $aprobado,
        ]);
    }

    private function suscriptor(FrioCampania $campania, string $autorizacion): FrioSuscriptor
    {
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900-'.uniqid(),
            'nombre' => 'ACERO '.uniqid(),
            'estado' => 'Prospecto',
        ]);

        $contacto = Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Ana',
            'apellidos' => 'Restrepo',
            'email_contacto' => uniqid('ana').'@empresa.com',
            'estado' => 'Activo',
        ]);

        return FrioSuscriptor::create([
            'campania_id' => $campania->id,
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'tipo_destinatario' => 'institucional',
            'base_legal' => 'b2b_institucional',
            'autorizacion_estado' => $autorizacion,
            'estado' => FrioSuscriptor::ESTADO_ACTIVO,
        ]);
    }

    #[Test]
    public function despues_del_ultimo_paso_comercial_una_empresa_no_recibe_el_de_autorizacion(): void
    {
        $campania = $this->campania();
        $this->paso($campania, 1, FrioPaso::TIPO_COMERCIAL);
        $this->paso($campania, 2, FrioPaso::TIPO_COMERCIAL);
        $ultimo = $this->paso($campania, 3, FrioPaso::TIPO_COMERCIAL);
        // The step of permission stayed in the sequence, with an order
        // that puts it at the end.
        $this->paso($campania, 99, FrioPaso::TIPO_AUTORIZACION);

        $empresa = $this->suscriptor($campania, FrioSuscriptor::AUTORIZACION_NO_REQUERIDA);

        $siguiente = app(PlanificadorEnviosService::class)
            ->siguientePasoPara($campania, $ultimo, $empresa);

        $this->assertNull(
            $siguiente,
            'Una empresa no autoriza nada: el paso de autorización no es para ella.'
        );
    }

    #[Test]
    public function una_persona_si_recibe_el_paso_de_autorizacion(): void
    {
        $campania = $this->campania();
        $primero = $this->paso($campania, 1, FrioPaso::TIPO_COMERCIAL);
        $autorizacion = $this->paso($campania, 2, FrioPaso::TIPO_AUTORIZACION);

        $persona = $this->suscriptor($campania, FrioSuscriptor::AUTORIZACION_PENDIENTE);

        $this->assertSame(
            $autorizacion->id,
            app(PlanificadorEnviosService::class)->siguientePasoPara($campania, $primero, $persona)?->id,
            'La persona sí tiene que autorizar: su paso sigue en la secuencia.'
        );
    }

    #[Test]
    public function un_paso_en_borrador_se_planea_pero_no_se_envia(): void
    {
        $campania = $this->campania();
        $primero = $this->paso($campania, 1, FrioPaso::TIPO_COMERCIAL);
        $borrador = $this->paso($campania, 2, FrioPaso::TIPO_COMERCIAL, aprobado: false);

        $empresa = $this->suscriptor($campania, FrioSuscriptor::AUTORIZACION_NO_REQUERIDA);
        $planificador = app(PlanificadorEnviosService::class);

        $this->assertSame(
            $borrador->id,
            $planificador->siguientePasoPara($campania, $primero, $empresa)?->id,
            'El plan se calcula antes de aprobar la copia: la fecha tiene que existir.'
        );

        $this->assertFalse(
            $planificador->aplica($borrador, $empresa),
            'Pero la copia sin aprobar no se manda.'
        );
    }

    #[Test]
    public function el_paso_pendiente_de_una_empresa_no_es_el_de_autorizacion(): void
    {
        $campania = $this->campania();
        $this->paso($campania, 1, FrioPaso::TIPO_COMERCIAL);
        $autorizacion = $this->paso($campania, 2, FrioPaso::TIPO_AUTORIZACION);

        $empresa = $this->suscriptor($campania, FrioSuscriptor::AUTORIZACION_NO_REQUERIDA);
        // The engine already advanced it to the permission step before
        // the rule existed.
        $empresa->proximo_paso_id = $autorizacion->id;
        $empresa->save();

        $pendiente = app(PlanificadorEnviosService::class)->pasoPendiente($campania, $empresa);

        $this->assertNotSame(
            $autorizacion->id,
            $pendiente?->id,
            'El paso guardado dejó de aplicar: el pendiente no puede ser el de autorización.'
        );

        $this->assertFalse(
            app(PlanificadorEnviosService::class)->aplica($autorizacion, $empresa),
            'Y si igual llegara a la cola, el job no lo manda.'
        );
    }
}
