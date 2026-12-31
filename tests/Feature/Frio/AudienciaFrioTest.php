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
}
