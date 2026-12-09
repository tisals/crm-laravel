<?php

namespace Tests\Feature\Resources;

use App\Empresas\Domain\Entities\EmpresaEnriquecida;
use App\Empresas\Http\Resources\EnriquecimientoResource;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PR5 of `complementar-entidad` — the shape of the enrichment payload as
 * served by the endpoints.
 */
class EnriquecimientoResourceTest extends TestCase
{
    #[Test]
    public function it_exposes_the_canonical_fields(): void
    {
        $enriched = new EmpresaEnriquecida(
            razon_social: 'Tecnoinnsoft S.A.S.',
            nit: '900123456',
            numero_empleados: 12,
            ciiu_codigo: '6202',
            ciiu_descripcion: 'Desarrollo de sistemas informáticos',
            clase_riesgo_num: 1,
            clase_riesgo_desc: 'I',
            sector_economico: 'Terciario',
            fuente_origen: 'socrata',
            enriquecido_at: '2026-11-18T10:00:00Z',
            enriquecimiento_hash: str_repeat('a', 64),
            ciiu_codigos: ['6202', '5310'],
        );

        $array = (new EnriquecimientoResource($enriched))->toArray(Request::create('/'));

        $this->assertSame([
            'nit',
            'razon_social',
            'numero_empleados',
            'ciiu_codigo',
            'ciiu_codigos',
            'ciiu_descripcion',
            'clase_riesgo_num',
            'clase_riesgo_desc',
            'sector_economico',
            'camara_comercio',
            'matricula',
            'fuente_origen',
            'enriquecido_at',
        ], array_keys($array));

        $this->assertSame('900123456', $array['nit']);
        $this->assertSame(12, $array['numero_empleados']);
        $this->assertSame(1, $array['clase_riesgo_num']);
        $this->assertSame('Terciario', $array['sector_economico']);
        // Every registered activity is exposed.
        $this->assertSame(['6202', '5310'], $array['ciiu_codigos']);
    }

    #[Test]
    public function it_exposes_a_null_class_when_the_decreto_does_not_classify_the_activity(): void
    {
        $enriched = new EmpresaEnriquecida(
            razon_social: 'X S.A.S.',
            nit: '900123456',
            numero_empleados: 0,
            ciiu_codigo: '9999',
            ciiu_descripcion: 'n/a',
            clase_riesgo_num: null,
            clase_riesgo_desc: '',
            sector_economico: 'Terciario',
            fuente_origen: 'socrata',
            enriquecido_at: '2026-11-18T10:00:00Z',
            enriquecimiento_hash: str_repeat('a', 64),
        );

        $array = (new EnriquecimientoResource($enriched))->toArray(Request::create('/'));

        $this->assertNull($array['clase_riesgo_num']);
    }
}
