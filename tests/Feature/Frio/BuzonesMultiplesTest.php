<?php

namespace Tests\Feature\Frio;

use App\Console\Commands\EnviarComunicadosFrioCommand;
use App\Frio\Jobs\EnviarComunicadoFrioJob;
use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Models\Entidad;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Modules\CRM\Models\Contacto;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The day's emails are spread among the MAILBOXES.
 *
 * The limit of the provider is per mailbox (Hostinger: 100/day), so several
 * mailboxes are several budgets and the day is distributed among them. With
 * the old rule (one account per day, the rotation) the ceiling of the day
 * stayed at ONE mailbox's budget no matter how many mailboxes there were:
 * with nine mailboxes it sent 100/day, not 900.
 */
class BuzonesMultiplesTest extends TestCase
{
    use RefreshDatabase;

    private function buzon(string $nombre, int $rotacion): FrioCuentaCorreo
    {
        $cuenta = FrioCuentaCorreo::create([
            'nombre' => $nombre,
            'host' => 'smtp.hostinger.com',
            'puerto' => 465,
            'usuario' => str_replace(' ', '', $nombre).'@tecnoinnsoft.com',
            'remitente_email' => str_replace(' ', '', $nombre).'@tecnoinnsoft.com',
            'activa' => true,
            'tope_diario' => 100,
            'envios_por_hora' => 12,
            'rotacion' => $rotacion,
            'jornada_inicio' => 7,
            'jornada_inicio_min' => 30,
            'jornada_fin' => 16,
        ]);

        $cuenta->clave = 'la-clave';
        $cuenta->save();

        return $cuenta;
    }

    #[Test]
    public function el_dia_se_reparte_entre_varios_buzones(): void
    {
        // Monday 2026-12-07, 9:15:30 in Bogota (inside the sending window).
        //
        // The second matters: the engine sends in the minute the allowance
        // GREW, and with 12/hour that happens every five minutes (at
        // 9:15, not at 9:16). A round that finds no growth waits for the
        // next one: that is the pace of the mailbox, not a bug.
        Carbon::setTestNow(now()->parse('2026-12-07 09:15:30', 'America/Bogota'));

        $buzon1 = $this->buzon('buzon uno', 0);
        $buzon2 = $this->buzon('buzon dos', 1);

        $campania = FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS-200',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'tope_diario' => 200,
            'activa' => true,
            'cuenta_correo_id' => $buzon1->id,
        ]);

        $paso = FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 1,
            'tipo' => 'comercial',
            'espera_dias' => 0,
            'asunto' => 'Un caso',
            'cuerpo' => 'Un caso.',
            'estado' => FrioPaso::ESTADO_APROBADO,
            'activo' => true,
        ]);

        for ($i = 1; $i <= 6; $i++) {
            $entidad = Entidad::create([
                'tipo_persona' => 'Juridica',
                'tipo_id' => 'NIT',
                'identificacion' => '900-'.uniqid(),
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
                'proximo_envio_at' => now()->subHour(),
            ]);
        }

        Queue::fake();

        $this->artisan('crm:frio-enviar', ['--campana' => 'TIS-200'])->assertSuccessful();

        $jobs = Queue::pushed(EnviarComunicadoFrioJob::class);

        $this->assertGreaterThan(0, $jobs->count(), 'No se encolo nada.');

        // Every job knows WHICH mailbox it leaves through, and the two
        // mailboxes share the day.
        $usados = $jobs->pluck('cuentaId')->unique()->sort()->values()->all();

        $this->assertCount(2, $usados, 'El dia tiene que repartirse entre los buzones, no quedarse en uno.');
        $this->assertContains($buzon1->id, $usados);
        $this->assertContains($buzon2->id, $usados);
    }

    #[Test]
    public function el_tope_del_dia_es_el_de_la_campana_y_no_se_entre(): void
    {
        Carbon::setTestNow(now()->parse('2026-12-07 09:16:00', 'America/Bogota'));

        $buzon = $this->buzon('buzon uno', 0);

        $campania = FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS-200',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'tope_diario' => 1,
            'activa' => true,
            'cuenta_correo_id' => $buzon->id,
        ]);

        $paso = FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 1,
            'tipo' => 'comercial',
            'espera_dias' => 0,
            'asunto' => 'Un caso',
            'cuerpo' => 'Un caso.',
            'estado' => FrioPaso::ESTADO_APROBADO,
            'activo' => true,
        ]);

        for ($i = 1; $i <= 3; $i++) {
            $entidad = Entidad::create([
                'tipo_persona' => 'Juridica',
                'tipo_id' => 'NIT',
                'identificacion' => '900-'.uniqid(),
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
                'proximo_envio_at' => now()->subHour(),
            ]);
        }

        Queue::fake();

        $this->artisan('crm:frio-enviar', ['--campana' => 'TIS-200'])->assertSuccessful();

        $this->assertLessThanOrEqual(1, Queue::pushed(EnviarComunicadoFrioJob::class)->count());
    }
}
