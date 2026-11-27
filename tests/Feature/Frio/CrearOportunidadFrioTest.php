<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Services\CrearOportunidadFrioService;
use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\CRM\Models\Contacto;
use Modules\CRM\Models\Oportunidad;
use Modules\CRM\Models\Pipeline;
use Modules\CRM\Models\PipelineEtapa;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The pipeline row of a cold contact.
 *
 * `oportunidad.codigo` is NOT NULL and UNIQUE, and the cold code is the
 * campaign's code plus the id of the row (the id is minted by the insert).
 * So the row goes in with a temporary placeholder and the final code is
 * stamped right after: the insert must NOT fail, and the row must never
 * keep the placeholder.
 */
class CrearOportunidadFrioTest extends TestCase
{
    use RefreshDatabase;

    private function campaniaConPipeline(): FrioCampania
    {
        $pipeline = Pipeline::create([
            'nombre' => 'Contacto frío TIS',
            'codigo' => 'FRIO_TIS',
            'activo' => true,
        ]);

        PipelineEtapa::create([
            'pipeline_id' => $pipeline->id,
            'nombre' => 'Suscrito',
            'orden' => 1,
        ]);

        return FrioCampania::create([
            'nombre' => 'TIS - Diagnostico digital SG-SST',
            'codigo' => 'TIS',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'pipeline_id' => $pipeline->id,
            'objetivo' => 'Que la empresa se registre al diagnostico.',
            'tope_diario' => 900,
            'activa' => false,
        ]);
    }

    #[Test]
    public function la_oportunidad_de_frio_se_crea_con_el_codigo_simple_de_la_campana(): void
    {
        $campania = $this->campaniaConPipeline();

        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900123456-1',
            'nombre' => 'ACME S.A.S.',
            'estado' => 'Prospecto',
            'linea_negocio' => 'Tecnoinnsoft',
        ]);

        $contacto = Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Ana',
            'apellidos' => 'Restrepo',
            'email_contacto' => 'contacto@acme.com',
        ]);

        $oportunidad = app(CrearOportunidadFrioService::class)->crear($entidad, $contacto, $campania);

        $this->assertNotNull($oportunidad);
        $this->assertSame('TIS-'.str_pad((string) $oportunidad->id, 6, '0', STR_PAD_LEFT), $oportunidad->codigo);

        // The row exists with the final code (never the temporary one).
        $this->assertSame(1, Oportunidad::where('pipeline_id', $campania->pipeline_id)->count());
        $this->assertSame(0, Oportunidad::where('codigo', 'like', 'TMP-%')->count());
    }

    #[Test]
    public function el_codigo_de_frio_no_quema_la_numeracion_de_la_oferta(): void
    {
        $campania = $this->campaniaConPipeline();

        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900123457-1',
            'nombre' => 'BETA S.A.S.',
            'estado' => 'Prospecto',
            'linea_negocio' => 'Tecnoinnsoft',
        ]);

        $contacto = Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Luis',
            'apellidos' => 'Pineda',
            'email_contacto' => 'info@beta.com',
        ]);

        $oportunidad = app(CrearOportunidadFrioService::class)->crear($entidad, $contacto, $campania);

        // The cold code is NOT an offer code: the offer numbering (GC-)
        // belongs to the quotation and stays untouched.
        $this->assertStringStartsWith('TIS-', (string) $oportunidad->codigo);
        $this->assertStringNotContainsString('GC-', (string) $oportunidad->codigo);
    }
}
