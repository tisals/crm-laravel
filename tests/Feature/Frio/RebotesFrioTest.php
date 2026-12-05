<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\PlanificadorEnviosService;
use App\Frio\Services\ReboteService;
use App\Models\Contacto;
use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The mailboxes that do not exist.
 *
 * The bounce of a cold campaign arrives by EMAIL to the sender's inbox
 * and says that the address does not exist. Without a record of that, the
 * next step of the sequence writes to the same dead address, and the big
 * campaign picks it up again from the spreadsheet.
 *
 * The record is of the MAILBOX: the same address is in two companies of
 * the directory (the spreadsheet has the same person twice).
 */
class RebotesFrioTest extends TestCase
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

        $campania = FrioCampania::create([
            'nombre' => 'TIS (piloto)',
            'codigo' => 'TIS-PILOTO',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'tope_diario' => 900,
            'activa' => true,
            'cuenta_correo_id' => $cuenta->id,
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

        return $campania;
    }

    private function suscriptor(FrioCampania $campania, string $email): FrioSuscriptor
    {
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'nombre' => 'EMPRESA '.uniqid(),
            'estado' => 'Prospecto',
        ]);

        $contacto = Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Contacto',
            'apellidos' => 'Prueba',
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

    #[Test]
    public function el_rebote_registra_el_buzon_y_detiene_la_secuencia(): void
    {
        $campania = $this->campania();
        $suscriptor = $this->suscriptor($campania, 'muerto@empresa.com');

        $resultado = app(ReboteService::class)->registrar(
            'muerto@empresa.com',
            '550-5.1.1',
            'La cuenta no existe'
        );

        $this->assertTrue($resultado['rebote']);
        $this->assertSame(1, $resultado['suscriptores'], 'El suscriptor del buzon muerto se detiene.');

        $suscriptor->refresh();

        $this->assertTrue((bool) $suscriptor->excluido);
        $this->assertStringContainsString('buzon no existe', (string) $suscriptor->excluido_motivo);
    }

    #[Test]
    public function el_motor_no_escribe_a_los_buzones_muertos(): void
    {
        $campania = $this->campania();
        $vivo = $this->suscriptor($campania, 'vivo@empresa.com');
        $muerto = $this->suscriptor($campania, 'muerto@empresa.com');

        app(ReboteService::class)->registrar('muerto@empresa.com', '550-5.1.1');

        $elegibles = app(PlanificadorEnviosService::class)->elegibles($campania, 50);

        $ids = $elegibles->pluck('id')->all();

        $this->assertContains($vivo->id, $ids);
        $this->assertNotContains($muerto->id, $ids, 'Un buzon que no existe no recibe otro correo.');
    }

    #[Test]
    public function el_rebote_alcanza_a_todos_los_contactos_del_mismo_buzon(): void
    {
        // The same mailbox is in two companies of the directory (the
        // spreadsheet has the same person twice).
        $entidadA = Entidad::create(['tipo_persona' => 'Juridica', 'nombre' => 'EMPRESA A', 'estado' => 'Prospecto']);
        $entidadB = Entidad::create(['tipo_persona' => 'Juridica', 'nombre' => 'EMPRESA B', 'estado' => 'Prospecto']);

        Contacto::create([
            'entidad_id' => $entidadA->id,
            'nombres' => 'Ana',
            'apellidos' => 'Ruiz',
            'email_contacto' => 'repetido@empresa.com',
            'estado' => 'Activo',
        ]);

        Contacto::create([
            'entidad_id' => $entidadB->id,
            'nombres' => 'Ana',
            'apellidos' => 'Ruiz',
            'email_contacto' => 'repetido@empresa.com',
            'estado' => 'Activo',
        ]);

        $resultado = app(ReboteService::class)->registrar('repetido@empresa.com', '550-5.1.1');

        $this->assertSame(2, $resultado['contactos'], 'El buzon muerto es el mismo en las dos empresas.');
    }

    #[Test]
    public function el_comando_registra_los_rebotes_de_un_archivo(): void
    {
        $this->artisan('crm:frio-rebote', [
            '--email' => ['uno@empresa.com, dos@empresa.com'],
            '--codigo' => '550-5.1.1',
        ])->assertExitCode(0);

        $emails = DB::table('email_rebote')->pluck('email')->all();

        $this->assertContains('uno@empresa.com', $emails);
        $this->assertContains('dos@empresa.com', $emails);
    }

    #[Test]
    public function un_buzon_se_puede_reactivar(): void
    {
        app(ReboteService::class)->registrar('vuelve@empresa.com', '550 5.4.1');

        $this->assertTrue(app(ReboteService::class)->esRebotado('vuelve@empresa.com'));

        $this->artisan('crm:frio-rebote', [
            '--email' => ['vuelve@empresa.com'],
            '--reactivar' => true,
        ])->assertExitCode(0);

        $this->assertFalse(app(ReboteService::class)->esRebotado('vuelve@empresa.com'));
    }
}
