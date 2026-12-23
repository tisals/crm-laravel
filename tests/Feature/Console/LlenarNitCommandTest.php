<?php

namespace Tests\Feature\Console;

use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The NIT that the enrichment resolved has to reach the field the CRM
 * shows (`identificacion`), and the identification is unique.
 */
class LlenarNitCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The `nit` column is not mass-assignable (the enrichment writes it
     * on purpose), so it is filled the same way here.
     */
    private function entidad(string $nombre, ?string $identificacion, ?string $nit): Entidad
    {
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => $identificacion,
            'nombre' => $nombre,
        ]);

        if ($nit !== null) {
            $entidad->forceFill(['nit' => $nit])->save();
        }

        return $entidad;
    }

    #[Test]
    public function pone_el_nit_del_enriquecimiento_en_la_identificacion(): void
    {
        $entidad = $this->entidad('ACERO S.A.S.', null, '901234567');

        $this->artisan('crm:llenar-nit')->assertSuccessful();

        $entidad->refresh();

        $this->assertSame('901234567', $entidad->identificacion);
        $this->assertSame('901234567', $entidad->nit);
    }

    #[Test]
    public function no_pisa_una_identificacion_que_ya_existe(): void
    {
        $entidad = $this->entidad('ACERO S.A.S.', '800111222', '901234567');

        $this->artisan('crm:llenar-nit')->assertSuccessful();

        $entidad->refresh();

        $this->assertSame('800111222', $entidad->identificacion, 'La identificacion que ya existia gana.');
        $this->assertSame('901234567', $entidad->nit);
    }

    #[Test]
    public function no_toma_un_nit_que_ya_tiene_otra_entidad(): void
    {
        $this->entidad('LA OTRA S.A.S.', '901234567', null);

        $entidad = $this->entidad('ACERO S.A.S.', null, '901234567');

        $this->artisan('crm:llenar-nit')->assertSuccessful();

        $entidad->refresh();

        $this->assertNull($entidad->identificacion, 'La identificacion es unica: no puede repetirse.');
        $this->assertSame('901234567', $entidad->nit);
    }

    #[Test]
    public function el_dry_run_no_toca_nada(): void
    {
        $entidad = $this->entidad('ACERO S.A.S.', null, '901234567');

        $this->artisan('crm:llenar-nit --dry-run')->assertSuccessful();

        $entidad->refresh();

        $this->assertNull($entidad->identificacion);
    }
}
