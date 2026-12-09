<?php

namespace Tests\Feature\Frio;

use App\Console\Commands\PilotoFrioCommand;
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
 * The pilot and the big campaign share the same companies.
 *
 * The pilot needs its own campaign (its own audience, its own metrics)
 * and the big one keeps all eight thousand, so the fifty are in BOTH.
 * Without a mark, the day the big campaign is activated those fifty
 * companies would receive the pilot's email AND the big campaign's one.
 *
 * These tests fix three things: that the fifty are marked, that the
 * engine skips the marked ones, and that arming the pilot AGAIN does not
 * disarm what was already armed (an approved copy stays approved, a
 * running campaign stays running).
 */
class PilotoFrioTest extends TestCase
{
    use RefreshDatabase;

    private function campania(string $codigo, bool $activa = false): FrioCampania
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
            'nombre' => 'TIS'.($codigo === 'TIS' ? '' : ' (piloto)'),
            'codigo' => $codigo,
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'tope_diario' => 900,
            'activa' => $activa,
            'cuenta_correo_id' => $cuenta->id,
            'diagnostico_url' => 'https://tecnoinnsoft.com/test-madurez-digital/',
        ]);
    }

    private function empresa(FrioCampania $campania, string $nombre): FrioSuscriptor
    {
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900-'.uniqid(),
            'nombre' => $nombre,
            'estado' => 'Prospecto',
            'linea_negocio' => 'Tecnoinnsoft',
        ]);

        $contacto = Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Ana',
            'apellidos' => 'Restrepo',
            'email_contacto' => strtolower($nombre).'@empresa.com',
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
        ]);
    }

    private function armar(): int
    {
        $this->artisan('crm:frio-piloto', ['--limite' => 3])->assertSuccessful();

        return (int) \Illuminate\Support\Facades\DB::table('frio_campania')
            ->where('codigo', 'TIS-PILOTO')->value('id');
    }

    #[Test]
    public function el_piloto_marca_las_empresas_en_la_campana_grande(): void
    {
        $grande = $this->campania('TIS');
        $this->empresa($grande, 'ACERO');
        $this->empresa($grande, 'BRONCE');
        $this->empresa($grande, 'COBRE');

        $pilotoId = $this->armar();

        $this->assertSame(3, FrioSuscriptor::where('campania_id', $grande->id)->where('excluido', true)->count());
        $this->assertSame(3, FrioSuscriptor::where('campania_id', $grande->id)->count(), 'No se pierde a nadie de la audiencia.');

        // The pilot has its own copy of them.
        $this->assertSame(3, FrioSuscriptor::where('campania_id', $pilotoId)->count());
    }

    #[Test]
    public function el_motor_no_escribe_a_los_marcados(): void
    {
        $grande = $this->campania('TIS');
        $suscriptor = $this->empresa($grande, 'ACERO');

        $paso = FrioPaso::create([
            'campania_id' => $grande->id,
            'orden' => 1,
            'tipo' => 'comercial',
            'espera_dias' => 0,
            'asunto' => 'Un caso',
            'cuerpo' => 'Un caso.',
            'estado' => 'aprobado',
        ]);

        $suscriptor->proximo_paso_id = $paso->id;
        $suscriptor->proximo_envio_at = now()->subMinute();
        $suscriptor->save();

        $planificador = app(PlanificadorEnviosService::class);

        // Not marked: it goes out.
        $this->assertTrue($planificador->elegibles($grande, 10)->contains('id', $suscriptor->id));

        // Marked: it does not.
        $suscriptor->excluido = true;
        $suscriptor->excluido_motivo = 'En el piloto TIS-PILOTO.';
        $suscriptor->save();

        $this->assertFalse($planificador->elegibles($grande, 10)->contains('id', $suscriptor->id));
    }

    #[Test]
    public function armar_de_nuevo_no_desarma_lo_que_ya_esta_armado(): void
    {
        $grande = $this->campania('TIS');
        $this->empresa($grande, 'ACERO');
        $this->empresa($grande, 'BRONCE');
        $this->empresa($grande, 'COBRE');

        $pilotoId = $this->armar();

        // It is armed: the steps are approved and the campaign is on.
        FrioPaso::where('campania_id', $pilotoId)->update(['estado' => 'aprobado', 'activo' => true]);
        FrioCampania::where('id', $pilotoId)->update(['activa' => true]);

        // Armed again.
        $this->artisan('crm:frio-piloto', ['--limite' => 3])->assertSuccessful();

        $this->assertSame('aprobado', FrioPaso::where('campania_id', $pilotoId)->orderBy('orden')->first()->estado);
        $this->assertTrue((bool) FrioCampania::where('id', $pilotoId)->value('activa'));
        $this->assertSame(3, FrioSuscriptor::where('campania_id', $pilotoId)->count());
    }
}
