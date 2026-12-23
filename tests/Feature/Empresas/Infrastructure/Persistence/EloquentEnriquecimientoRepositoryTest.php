<?php

namespace Tests\Feature\Empresas\Infrastructure\Persistence;

use App\Empresas\Domain\Entities\EmpresaEnriquecida;
use App\Empresas\Domain\Ports\EnriquecimientoRepository;
use App\Empresas\Infrastructure\Persistence\EloquentEnriquecimientoRepository;
use App\Models\Contacto;
use App\Models\Entidad;
use App\Models\Persona;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PR3 of `complementar-entidad` â€” work-unit 3.9 (RED).
 *
 * Verifies the Eloquent adapter fulfils the repository port:
 *   - upsert: completes the entity's own columns
 *   - findByEntidadId: returns the entity or null
 *   - candidatos: returns the stored candidate list
 *   - needsSelection: reads the enrichment_status column
 */
class EloquentEnriquecimientoRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private function makeEntidad(): Entidad
    {
        return Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900123456-7',
            'nombre' => 'ACME S.A.S.',
            'dominio' => 'acmein.com',
        ]);
    }

    private function makePayload(): EmpresaEnriquecida
    {
        return EmpresaEnriquecida::fromArray([
            'razon_social' => 'ACME S.A.S.',
            'nit' => '900123456-7',
            'numero_empleados' => 25,
            'ciiu_codigo' => '6202',
            'ciiu_codigos' => ['6202', '5310'],
            'ciiu_descripcion' => 'Desarrollo de sistemas',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'Terciario',
            'sector_economico' => 'Servicios',
            'camara_comercio' => 'BOGOTA',
            'matricula' => '1234567',
            'fuente_origen' => 'socrata',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]);
    }

    private function repo(): EnriquecimientoRepository
    {
        return $this->app->make(EnriquecimientoRepository::class);
    }

    #[Test]
    public function upsert_completes_the_entity_columns(): void
    {
        $entidad = $this->makeEntidad();
        $payload = $this->makePayload();

        $this->repo()->upsert($entidad->id, $payload);

        $row = Entidad::find($entidad->id);
        $this->assertNotNull($row);
        $this->assertSame('900123456-7', $row->nit);
        $this->assertSame('6202', $row->ciiu_codigo);
        $this->assertSame(['6202', '5310'], $row->ciiu_codigos);
        $this->assertSame('BOGOTA', $row->camara_comercio);
        $this->assertSame('1234567', $row->matricula);
        $this->assertSame('enriched', $row->enrichment_status);
        // The headcount the source resolved fills the entity's own column.
        $this->assertSame(25, $row->cantidad_empleados);
    }

    #[Test]
    public function upsert_overwrites_the_entity_in_place(): void
    {
        $entidad = $this->makeEntidad();
        $this->repo()->upsert($entidad->id, $this->makePayload());

        $payload2 = EmpresaEnriquecida::fromArray([
            'razon_social' => 'ACME UPDATED',
            'nit' => '999',
            'numero_empleados' => 50,
            'ciiu_codigo' => '6203',
            'ciiu_descripcion' => 'New desc',
            'clase_riesgo_num' => 2,
            'clase_riesgo_desc' => 'Medio',
            'sector_economico' => 'Servicios',
            'fuente_origen' => 'rues',
            'enriquecido_at' => '2026-10-04T00:00:00Z',
            'enriquecimiento_hash' => str_repeat('b', 64),
        ]);

        $this->repo()->upsert($entidad->id, $payload2);

        $row = Entidad::find($entidad->id);
        $this->assertSame('999', $row->nit);
        $this->assertSame('6203', $row->ciiu_codigo);
    }

    #[Test]
    public function upsert_keeps_the_headcount_when_the_source_does_not_know_it(): void
    {
        $entidad = $this->makeEntidad();
        $entidad->forceFill(['cantidad_empleados' => 12])->save();

        $payload = EmpresaEnriquecida::fromArray([
            'razon_social' => 'ACME S.A.S.',
            'nit' => '900123456-7',
            'numero_empleados' => 0,
            'ciiu_codigo' => '6202',
            'ciiu_descripcion' => 'Desarrollo de sistemas',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'I',
            'sector_economico' => 'Servicios',
            'fuente_origen' => 'socrata',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]);

        $this->repo()->upsert($entidad->id, $payload);

        $this->assertSame(12, Entidad::find($entidad->id)->cantidad_empleados);
    }

    #[Test]
    public function it_records_the_legal_representative_as_a_person_and_a_contact(): void
    {
        $entidad = $this->makeEntidad();

        $this->repo()->upsert($entidad->id, EmpresaEnriquecida::fromArray([
            'razon_social' => 'ACME S.A.S.',
            'nit' => '900123456-7',
            'numero_empleados' => 0,
            'ciiu_codigo' => '6202',
            'ciiu_descripcion' => 'Desarrollo de sistemas',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'I',
            'sector_economico' => 'Servicios',
            'tipo_sociedad' => 'SOCIEDAD COMERCIAL',
            'organizacion_juridica' => 'SOCIEDADES POR ACCIONES SIMPLIFICADAS SAS',
            'sigla' => 'ACME',
            'representante_legal' => 'AADIL HMAMOUCH',
            'representante_legal_id' => 'NNCPH1656',
            'fuente_origen' => 'rues',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]));

        // The company keeps its legal form.
        $row = Entidad::find($entidad->id);
        $this->assertSame('SOCIEDAD COMERCIAL', $row->tipo_sociedad);
        $this->assertSame('ACME', $row->sigla);

        // The representative becomes a person...
        $persona = Persona::where('nombres', 'AADIL HMAMOUCH')->first();
        $this->assertNotNull($persona);
        $this->assertSame('NNCPH1656', $persona->identificacion_numero);

        // ...and a contact of the entity.
        $contacto = Contacto::where('entidad_id', $entidad->id)
            ->where('cargo', 'Representante Legal')
            ->first();
        $this->assertNotNull($contacto);
        $this->assertSame($persona->id, (int) $contacto->persona_id);
        $this->assertSame('rues', $contacto->fuente);
    }

    #[Test]
    public function it_does_not_record_a_representative_that_is_a_company(): void
    {
        // 20,6% of the representatives the registry publishes are another
        // COMPANY (they carry a legal form or a tax id), not a person.
        $entidad = $this->makeEntidad();

        $this->repo()->upsert($entidad->id, EmpresaEnriquecida::fromArray([
            'razon_social' => 'ACME S.A.S.',
            'nit' => '900123456-7',
            'numero_empleados' => 0,
            'ciiu_codigo' => '6202',
            'ciiu_descripcion' => 'Desarrollo de sistemas',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'I',
            'sector_economico' => 'Servicios',
            'representante_legal' => '1717 FREEMASON COFFEE COMPANY S.A.S.',
            'representante_legal_id' => '900836120',
            'fuente_origen' => 'rues',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]));

        $this->assertSame(0, Persona::count());
        $this->assertSame(0, Contacto::where('cargo', 'Representante Legal')->count());
    }

    #[Test]
    public function it_does_not_record_a_representative_that_is_junk(): void
    {
        // 4,6% of the field is "-" or ".  .".
        $entidad = $this->makeEntidad();

        $this->repo()->upsert($entidad->id, EmpresaEnriquecida::fromArray([
            'razon_social' => 'ACME S.A.S.',
            'nit' => '900123456-7',
            'numero_empleados' => 0,
            'ciiu_codigo' => '6202',
            'ciiu_descripcion' => 'Desarrollo de sistemas',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'I',
            'sector_economico' => 'Servicios',
            'representante_legal' => '-',
            'representante_legal_id' => '0000000000000',
            'fuente_origen' => 'rues',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]));

        $this->assertSame(0, Persona::count());
        $this->assertSame(0, Contacto::where('cargo', 'Representante Legal')->count());
    }

    #[Test]
    public function it_does_not_duplicate_the_representative_on_a_second_run(): void
    {
        $entidad = $this->makeEntidad();
        $payload = EmpresaEnriquecida::fromArray([
            'razon_social' => 'ACME S.A.S.',
            'nit' => '900123456-7',
            'numero_empleados' => 0,
            'ciiu_codigo' => '6202',
            'ciiu_descripcion' => 'Desarrollo de sistemas',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'I',
            'sector_economico' => 'Servicios',
            'representante_legal' => 'AADIL HMAMOUCH',
            'representante_legal_id' => 'NNCPH1656',
            'fuente_origen' => 'rues',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]);

        $this->repo()->upsert($entidad->id, $payload);
        $this->repo()->upsert($entidad->id, $payload);

        $this->assertSame(1, Persona::count());
        $this->assertSame(1, Contacto::where('entidad_id', $entidad->id)->count());
    }

    #[Test]
    public function upsert_llena_el_nit_del_crm_cuando_esta_vacio(): void
    {
        // The NIT the registry resolves has to land on the field the CRM
        // SHOWS and validates (`identificacion`), not only on `nit`: a NIT
        // nobody can see is a NIT the owner has to type by hand.
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => null,
            'nombre' => 'ACERO S.A.S.',
        ]);

        $this->repo()->upsert($entidad->id, EmpresaEnriquecida::fromArray([
            'razon_social' => 'ACERO S.A.S.',
            'nit' => '901234567',
            'numero_empleados' => 0,
            'ciiu_codigo' => '6201',
            'ciiu_descripcion' => 'Programacion',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'I',
            'sector_economico' => 'Servicios',
            'fuente_origen' => 'rues',
            'enriquecido_at' => '2026-12-17T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('c', 64),
        ]));

        $row = Entidad::find($entidad->id);

        $this->assertSame('901234567', $row->identificacion, 'El NIT tiene que verse en el CRM.');
        $this->assertSame('901234567', $row->nit);
    }

    #[Test]
    public function upsert_no_pisa_una_identificacion_que_ya_existe(): void
    {
        // The entity already carries an identification: it wins. The
        // registry's NIT goes to its own column.
        $entidad = $this->makeEntidad();

        $this->repo()->upsert($entidad->id, EmpresaEnriquecida::fromArray([
            'razon_social' => 'ACME S.A.S.',
            'nit' => '999888777',
            'numero_empleados' => 0,
            'ciiu_codigo' => '6202',
            'ciiu_descripcion' => 'Desarrollo',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'I',
            'sector_economico' => 'Servicios',
            'fuente_origen' => 'rues',
            'enriquecido_at' => '2026-12-17T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('d', 64),
        ]));

        $row = Entidad::find($entidad->id);

        $this->assertSame('900123456-7', $row->identificacion);
        $this->assertSame('999888777', $row->nit);
    }

    #[Test]
    public function upsert_no_toma_un_nit_que_ya_tiene_otra_entidad(): void
    {
        // The identification is unique: two entities cannot carry the same
        // NIT. When the registry's NIT already belongs to somebody else,
        // this entity keeps its (empty) identification and the NIT stays in
        // its own column. Those two entities are a homonymy for the merge.
        Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '901234567',
            'nombre' => 'LA OTRA S.A.S.',
        ]);

        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => null,
            'nombre' => 'ACERO S.A.S.',
        ]);

        $this->repo()->upsert($entidad->id, EmpresaEnriquecida::fromArray([
            'razon_social' => 'ACERO S.A.S.',
            'nit' => '901234567',
            'numero_empleados' => 0,
            'ciiu_codigo' => '6201',
            'ciiu_descripcion' => 'Programacion',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'I',
            'sector_economico' => 'Servicios',
            'fuente_origen' => 'rues',
            'enriquecido_at' => '2026-12-17T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('e', 64),
        ]));

        $row = Entidad::find($entidad->id);

        $this->assertNull($row->identificacion, 'No puede repetirse una identificacion.');
        $this->assertSame('901234567', $row->nit, 'El NIT igual queda en su columna.');
    }

    #[Test]
    public function find_by_entidad_id_returns_null_when_the_entity_does_not_exist(): void
    {
        $this->assertNull($this->repo()->findByEntidadId(999999));
    }

    #[Test]
    public function find_by_entidad_id_returns_the_entity(): void
    {
        $entidad = $this->makeEntidad();
        $this->repo()->upsert($entidad->id, $this->makePayload());

        $row = $this->repo()->findByEntidadId($entidad->id);

        $this->assertInstanceOf(Entidad::class, $row);
        $this->assertSame($entidad->id, $row->id);
    }

    #[Test]
    public function candidatos_returns_empty_when_the_entity_has_none(): void
    {
        $entidad = $this->makeEntidad();
        $this->assertSame([], $this->repo()->candidatos($entidad->id));
    }

    #[Test]
    public function candidatos_returns_empty_after_the_enrichment_finished(): void
    {
        $entidad = $this->makeEntidad();
        $this->repo()->upsert($entidad->id, $this->makePayload());

        $this->assertSame([], $this->repo()->candidatos($entidad->id));
    }

    #[Test]
    public function candidatos_round_trip_via_record_needs_selection(): void
    {
        $entidad = $this->makeEntidad();
        /** @var EloquentEnriquecimientoRepository $repo */
        $repo = $this->app->make(EnriquecimientoRepository::class);

        $candidates = [
            ['razon_social' => 'A', 'nit' => '111', 'fuente_origen' => 'socrata'],
            ['razon_social' => 'B', 'nit' => '222', 'fuente_origen' => 'socrata'],
        ];

        $repo->recordNeedsSelection($entidad->id, $candidates);

        $this->assertSame($candidates, $repo->candidatos($entidad->id));
    }

    #[Test]
    public function needs_selection_returns_false_when_nothing_is_pending(): void
    {
        $entidad = $this->makeEntidad();
        $this->assertFalse($this->repo()->needsSelection($entidad->id));
    }

    #[Test]
    public function needs_selection_returns_true_when_the_status_is_needs_selection(): void
    {
        $entidad = $this->makeEntidad();
        /** @var EloquentEnriquecimientoRepository $repo */
        $repo = $this->app->make(EnriquecimientoRepository::class);

        $repo->recordNeedsSelection($entidad->id, [
            ['razon_social' => 'A', 'nit' => '1', 'fuente_origen' => 'socrata'],
        ]);

        $this->assertTrue($repo->needsSelection($entidad->id));
    }

    // â”€â”€ markFailed â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    #[Test]
    public function mark_failed_marks_a_pending_entity_as_failed(): void
    {
        $entidad = $this->makeEntidad();

        $this->repo()->markFailed($entidad->id);

        $this->assertSame('failed', Entidad::find($entidad->id)->enrichment_status);
    }

    #[Test]
    public function mark_failed_does_not_downgrade_an_already_enriched_entity(): void
    {
        $entidad = $this->makeEntidad();
        $this->repo()->upsert($entidad->id, $this->makePayload());

        // A re-run that transiently finds nothing must not hide the data
        // the entity already has.
        $this->repo()->markFailed($entidad->id);

        $row = Entidad::find($entidad->id);

        $this->assertSame('enriched', $row->enrichment_status);
        $this->assertSame('900123456-7', $row->nit);
        $this->assertSame('6202', $row->ciiu_codigo);
    }

    #[Test]
    public function mark_failed_does_not_drop_a_pending_homonymy(): void
    {
        $entidad = $this->makeEntidad();
        /** @var EloquentEnriquecimientoRepository $repo */
        $repo = $this->app->make(EnriquecimientoRepository::class);

        $repo->recordNeedsSelection($entidad->id, [
            ['razon_social' => 'A', 'nit' => '1', 'fuente_origen' => 'socrata'],
        ]);

        $repo->markFailed($entidad->id);

        $this->assertSame('needs_selection', Entidad::find($entidad->id)->enrichment_status);
        $this->assertCount(1, $repo->candidatos($entidad->id));
    }

    #[Test]
    public function record_needs_selection_does_not_downgrade_an_already_enriched_entity(): void
    {
        $entidad = $this->makeEntidad();
        $this->repo()->upsert($entidad->id, $this->makePayload());

        // A re-run that finds an ambiguous name must not replace the data
        // the entity already has with a question.
        $this->repo()->recordNeedsSelection($entidad->id, [
            ['razon_social' => 'A', 'nit' => '1', 'fuente_origen' => 'socrata'],
        ]);

        $row = Entidad::find($entidad->id);

        $this->assertSame('enriched', $row->enrichment_status);
        $this->assertSame('900123456-7', $row->nit);
    }
}
