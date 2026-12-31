<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Services\AudienciaFrioService;
use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\CRM\Models\Contacto;
use Modules\CRM\Models\Etiqueta;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * La audiencia de una campana en frio se CALCULA por criterios (incluidas las etiquetas).
 *
 * Antes la audiencia era una lista materializada a mano: "los que hicieron el test y no
 * han reservado" no se podia pedir. Con las etiquetas, si.
 */
class AudienciaFrioTest extends TestCase
{
    use RefreshDatabase;

    private function campana(array $criterios): FrioCampania
    {
        return FrioCampania::create([
            'nombre'      => 'Rutas de Equilibrio de Liderazgo',
            'codigo'      => 'LIDERAZGO_TEST',
            'marca'       => 'Deseguridad',
            'dominio'     => 'deseguridad.net',
            'criterios'   => json_encode($criterios),
            'tope_diario' => 100,
            'activa'      => 0,
        ]);
    }

    private function empresa(string $nombre): Entidad
    {
        return Entidad::create([
            'tipo_persona' => 'Juridica',
            'nombre'       => $nombre,
            'estado'       => 'Prospecto',
            'linea_negocio' => 'Deseguridad',
        ]);
    }

    private function persona(Entidad $entidad, string $email, string $etiquetas = ''): Contacto
    {
        $contacto = Contacto::create([
            'entidad_id'    => $entidad->id,
            'nombres'       => 'Ana',
            'apellidos'     => 'Prueba',
            'email_contacto' => $email,
        ]);

        foreach (array_filter(array_map('trim', explode(',', $etiquetas))) as $nombre) {
            $etiqueta = Etiqueta::firstOrCreate(['nombre' => $nombre], ['estado' => 'Activo']);
            $contacto->etiquetas()->syncWithoutDetaching([$etiqueta->id]);
        }

        return $contacto;
    }

    #[Test]
    public function la_audiencia_se_calcula_por_etiquetas(): void
    {
        $entidad = $this->empresa('COMERCIAL NUEVA S.A.S.');
        $this->persona($entidad, 'hizo@empresa.co', 'Test de Liderazgo, Hizo el test, Ruta B');
        $this->persona($entidad, 'no-hizo@empresa.co', 'Test de Liderazgo');

        $campania = $this->campana(['etiquetas' => ['Hizo el test']]);
        $servicio = new AudienciaFrioService();

        $contactos = $servicio->contactos($campania);

        $this->assertCount(1, $contactos);
        $this->assertSame('hizo@empresa.co', Contacto::find($contactos[0]['contacto_id'])->email_contacto);
    }

    #[Test]
    public function la_exclusion_saca_a_quien_ya_reservo(): void
    {
        $entidad = $this->empresa('COMERCIAL NUEVA S.A.S.');
        $this->persona($entidad, 'pendiente@empresa.co', 'Hizo el test');
        $this->persona($entidad, 'reservo@empresa.co', 'Hizo el test, Reservó el lugar');

        $campania = $this->campana([
            'etiquetas'         => ['Hizo el test'],
            'excluir_etiquetas' => ['Reservó el lugar'],
        ]);
        $servicio = new AudienciaFrioService();

        $contactos = $servicio->contactos($campania);

        $this->assertCount(1, $contactos);
        $this->assertSame('pendiente@empresa.co', Contacto::find($contactos[0]['contacto_id'])->email_contacto);
    }

    #[Test]
    public function la_proyeccion_deja_un_suscriptor_por_contacto_y_es_idempotente(): void
    {
        $entidad = $this->empresa('COMERCIAL NUEVA S.A.S.');
        $this->persona($entidad, 'hizo@empresa.co', 'Hizo el test');

        $campania = $this->campana(['etiquetas' => ['Hizo el test']]);
        $servicio = new AudienciaFrioService();

        $primera = $servicio->proyectar($campania);
        $this->assertSame(1, $primera['nuevos']);

        $segunda = $servicio->proyectar($campania);
        $this->assertSame(0, $segunda['nuevos']);
        $this->assertSame(1, $segunda['existentes']);

        $suscriptor = \App\Frio\Models\FrioSuscriptor::where('campania_id', $campania->id)->first();
        $this->assertNotNull($suscriptor);
        $this->assertSame(AudienciaFrioService::BASE_TEST, $suscriptor->base_legal);
        $this->assertSame('autorizado', $suscriptor->autorizacion_estado);
        $this->assertSame('activo', $suscriptor->estado);
    }

    #[Test]
    public function sin_criterios_no_hay_audiencia(): void
    {
        $entidad = $this->empresa('COMERCIAL NUEVA S.A.S.');
        $this->persona($entidad, 'hizo@empresa.co', 'Hizo el test');

        $campania = $this->campana([]);
        $servicio = new AudienciaFrioService();

        $this->assertCount(0, $servicio->contactos($campania));
    }

    #[Test]
    public function el_mismo_correo_en_dos_empresas_es_un_solo_destinatario(): void
    {
        $empresaA = $this->empresa('EMPRESA A S.A.S.');
        $empresaB = $this->empresa('EMPRESA B S.A.S.');

        $contactoA = $this->persona($empresaA, 'consultor@riesgos.co', '');
        $contactoB = $this->persona($empresaB, 'consultor@riesgos.co', '');

        $this->cotizacion($empresaA, $contactoA, now()->subDays(10)->toDateString());
        $this->cotizacion($empresaB, $contactoB, now()->subDay()->toDateString());

        $campania = $this->campana(['solo_cotizaciones' => true]);
        $servicio = new AudienciaFrioService();

        $contactos = $servicio->contactos($campania);

        $this->assertCount(1, $contactos);
        $this->assertSame($contactoB->id, $contactos[0]['contacto_id']);
    }

    #[Test]
    public function la_purga_saca_a_quien_ya_no_esta_en_la_audiencia(): void
    {
        $entidad = $this->empresa('COMERCIAL NUEVA S.A.S.');
        $hizo = $this->persona($entidad, 'hizo@empresa.co', 'Hizo el test');
        $this->persona($entidad, 'reservo@empresa.co', 'Hizo el test, Reservó el lugar');

        $campania = $this->campana(['etiquetas' => ['Hizo el test']]);
        $servicio = new AudienciaFrioService();

        $servicio->proyectar($campania);
        $this->assertSame(2, \App\Frio\Models\FrioSuscriptor::where('campania_id', $campania->id)->count());

        // Ahora la audiencia excluye a quien reservo: la purga lo saca de la campana.
        $campania->criterios = json_encode([
            'etiquetas' => ['Hizo el test'],
            'excluir_etiquetas' => ['Reservó el lugar'],
        ]);
        $campania->save();

        $resultado = $servicio->proyectar($campania, true);

        $this->assertSame(1, $resultado['eliminados']);
        $this->assertSame(1, \App\Frio\Models\FrioSuscriptor::where('campania_id', $campania->id)->count());
        $this->assertSame(
            $hizo->id,
            (int) \App\Frio\Models\FrioSuscriptor::where('campania_id', $campania->id)->value('contacto_id')
        );
    }

    #[Test]
    public function un_correo_que_ya_reboto_nace_excluido(): void
    {
        $entidad = $this->empresa('COMERCIAL NUEVA S.A.S.');
        $vivo = $this->persona($entidad, 'vivo@empresa.co', 'Hizo el test');
        $muerto = $this->persona($entidad, 'muerto@empresa.co', 'Hizo el test');

        \App\Frio\Models\EmailRebote::create([
            'email' => 'muerto@empresa.co',
            'codigo' => '550',
            'motivo' => 'Mailbox not found',
            'veces' => 1,
            'marcado_at' => now(),
        ]);

        $campania = $this->campana(['etiquetas' => ['Hizo el test']]);
        $servicio = new AudienciaFrioService();
        $servicio->proyectar($campania);

        $suscriptorVivo = \App\Frio\Models\FrioSuscriptor::where('campania_id', $campania->id)
            ->where('contacto_id', $vivo->id)->first();
        $suscriptorMuerto = \App\Frio\Models\FrioSuscriptor::where('campania_id', $campania->id)
            ->where('contacto_id', $muerto->id)->first();

        $this->assertNotNull($suscriptorVivo);
        $this->assertNotNull($suscriptorMuerto);
        $this->assertFalse((bool) $suscriptorVivo->excluido);
        $this->assertTrue((bool) $suscriptorMuerto->excluido);
        $this->assertStringContainsString('550', (string) $suscriptorMuerto->excluido_motivo);
    }

    /**
     * Una cotizacion de la linea de la campana para esa empresa y ese contacto.
     */
    private function cotizacion(Entidad $empresa, Contacto $contacto, string $fecha): void
    {
        \Illuminate\Support\Facades\DB::table('oportunidad')->insert([
            'entidad_id' => $empresa->id,
            'contacto_id' => $contacto->id,
            'codigo' => 'COT-' . uniqid(),
            'fecha' => $fecha,
            'estado' => 'Activa',
            'linea_negocio' => 'Deseguridad',
            'fuente_canal' => 'Frio',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
