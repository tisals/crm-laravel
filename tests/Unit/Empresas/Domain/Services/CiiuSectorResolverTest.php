<?php

namespace Tests\Unit\Empresas\Domain\Services;

use App\Empresas\Domain\Services\CiiuSectorResolver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PR5 of `complementar-entidad` — the economic sector of a CIIU.
 *
 * The Decreto 768/2022 table has no sector column: the sector comes from
 * the DANE CIIU Rev. 4 structure (section letter / division).
 */
class CiiuSectorResolverTest extends TestCase
{
    #[Test]
    public function it_resolves_the_primary_sector(): void
    {
        // A — agricultura, B — minería.
        $this->assertSame('Primario', CiiuSectorResolver::resolve('A0111'));
        $this->assertSame('Primario', CiiuSectorResolver::resolve('B1410'));
        // Divisions 01-09 → agricultura + minería.
        $this->assertSame('Primario', CiiuSectorResolver::resolve('0111'));
        $this->assertSame('Primario', CiiuSectorResolver::resolve('0161'));
    }

    #[Test]
    public function it_resolves_the_secondary_sector(): void
    {
        // C — manufactura, D — energía, E — agua, F — construcción.
        $this->assertSame('Secundario', CiiuSectorResolver::resolve('C1312'));
        $this->assertSame('Secundario', CiiuSectorResolver::resolve('D3511'));
        $this->assertSame('Secundario', CiiuSectorResolver::resolve('E3601'));
        $this->assertSame('Secundario', CiiuSectorResolver::resolve('F4110'));
        // Divisions 10-42 → manufactura + industria + construcción.
        $this->assertSame('Secundario', CiiuSectorResolver::resolve('1312'));
        $this->assertSame('Secundario', CiiuSectorResolver::resolve('2670'));
        $this->assertSame('Secundario', CiiuSectorResolver::resolve('4110'));
    }

    #[Test]
    public function it_resolves_the_tertiary_sector(): void
    {
        // G — comercio … S — otros servicios.
        $this->assertSame('Terciario', CiiuSectorResolver::resolve('G4620'));
        $this->assertSame('Terciario', CiiuSectorResolver::resolve('I5611'));
        $this->assertSame('Terciario', CiiuSectorResolver::resolve('S9609'));
        // Divisions 45-99 → comercio … otros servicios.
        $this->assertSame('Terciario', CiiuSectorResolver::resolve('4620'));
        $this->assertSame('Terciario', CiiuSectorResolver::resolve('9609'));
    }

    #[Test]
    public function it_reads_the_socrata_field_with_letter_code_and_description(): void
    {
        $this->assertSame(
            'Terciario',
            CiiuSectorResolver::resolve('S9609 ** Otras actividades de servicios personales n.c.p.'),
        );
    }

    #[Test]
    public function it_reads_the_seven_digit_decreto_code(): void
    {
        // 1960901 = riesgo 1 + CIIU 9609 + subactividad 01.
        $this->assertSame('Terciario', CiiuSectorResolver::resolve('1960901'));
    }

    #[Test]
    public function it_returns_null_for_an_unusable_input(): void
    {
        $this->assertNull(CiiuSectorResolver::resolve(null));
        $this->assertNull(CiiuSectorResolver::resolve(''));
        $this->assertNull(CiiuSectorResolver::resolve('   '));
        $this->assertNull(CiiuSectorResolver::resolve('ABCDE'));
    }

    #[Test]
    public function it_falls_back_to_the_numeric_route_for_a_non_section_letter(): void
    {
        // 'X' is not a DANE section → the numeric code decides.
        $this->assertSame('Secundario', CiiuSectorResolver::resolve('X1234'));
    }
}
