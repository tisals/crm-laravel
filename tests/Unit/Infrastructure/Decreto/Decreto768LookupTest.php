<?php

namespace Tests\Unit\Infrastructure\Decreto;

use App\Empresas\Infrastructure\Decreto\Decreto768Lookup;
use App\Empresas\Infrastructure\Decreto\Decreto768Matrix;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Decreto 768/2022 lookup — contract against the real matrix.
 *
 * The matrix is loaded from `database/csv/decreto_768.csv` (the official
 * "Anexo técnico" table of Decreto 768 de 2022). The fixtures below use
 * codes and descriptions taken verbatim from that table:
 *
 *   0111 → class II for every activity   (single class → resolves by code)
 *   0161 → classes II, IV and V          (three classes → needs description)
 *   4620 → classes I and II              (two classes → needs description)
 */
class Decreto768LookupTest extends TestCase
{
    #[Test]
    public function matrix_is_loaded_from_the_canonical_csv(): void
    {
        $entries = Decreto768Matrix::entries();
        $alternativas = Decreto768Matrix::alternatives();

        // 493 distinct CIIU codes in the Decreto table: 364 with a single
        // risk class and 129 carrying more than one.
        $this->assertSame(493, count($entries) + count($alternativas));
        $this->assertCount(364, $entries);
        $this->assertCount(129, $alternativas);
    }

    #[Test]
    public function lookup_resolves_a_single_class_code(): void
    {
        $result = Decreto768Lookup::lookup('0111');

        $this->assertIsArray($result);
        $this->assertSame(2, $result['clase_riesgo_ul_num']);
        $this->assertSame('II', $result['clase_riesgo_ul_desc']);
        $this->assertSame('decreto_768/2022', $result['fuente']);
    }

    #[Test]
    public function lookup_returns_null_for_a_code_with_several_classes_and_no_description(): void
    {
        // 0161 carries classes II, IV and V. Without the description of the
        // activity the Decreto cannot pick one, and the lookup MUST NOT guess.
        $this->assertNull(Decreto768Lookup::lookup('0161'));
    }

    #[Test]
    public function lookup_resolves_an_ambiguous_code_by_description(): void
    {
        $result = Decreto768Lookup::lookup(
            '0161',
            'Actividades de apoyo a la agricultura, incluye la fumigación y fertilización aérea.'
        );

        $this->assertIsArray($result);
        $this->assertSame(5, $result['clase_riesgo_ul_num']);
        $this->assertSame('V', $result['clase_riesgo_ul_desc']);
        $this->assertSame('01', $result['codigo_adicional']);
    }

    #[Test]
    public function lookup_resolves_an_ambiguous_code_from_the_socrata_field(): void
    {
        // Socrata's `ciiu_1` carries the section letter, the code and the
        // description: "S0161 ** <descripción>".
        $result = Decreto768Lookup::lookup(
            'S0161 ** Actividades de apoyo a la agricultura, incluye suministro o alquiler de '
            . 'maquinaria agrícola con operadores y personal.'
        );

        $this->assertIsArray($result);
        $this->assertSame(4, $result['clase_riesgo_ul_num']);
        $this->assertSame('IV', $result['clase_riesgo_ul_desc']);
    }

    #[Test]
    public function lookup_returns_null_when_the_description_ties_several_classes(): void
    {
        // Every activity of 0161 starts with "Actividades de apoyo a la
        // agricultura", so this description matches classes II, IV and V.
        $this->assertNull(Decreto768Lookup::lookup('0161', 'Actividades de apoyo a la agricultura'));
    }

    #[Test]
    public function lookup_normalizes_the_seven_digit_decreto_code(): void
    {
        // "2016101" = risk class 2 + CIIU 0161 + subactivity 01.
        $result = Decreto768Lookup::lookup(
            '2016101',
            'Actividades de apoyo a la agricultura, incluye la fumigación y fertilización aérea.'
        );

        $this->assertIsArray($result);
        $this->assertSame(5, $result['clase_riesgo_ul_num']);
    }

    // -----------------------------------------------------------------
    // A company can register up to FOUR activities; the level that
    // applies to the employer is the HIGHEST risk among them (the
    // classes run I = minimo to V = maximo).
    // -----------------------------------------------------------------

    #[Test]
    public function lookup_many_returns_the_highest_class_of_the_activities(): void
    {
        // 6202 → I (software), 5310 → IV (warehousing), 0111 → II.
        $result = Decreto768Lookup::lookupMany(['6202', '5310', '0111']);

        $this->assertIsArray($result);
        $this->assertSame(4, $result['clase_riesgo_ul_num']);
        $this->assertSame('IV', $result['clase_riesgo_ul_desc']);
        $this->assertSame('5310', $result['ciiu']);
    }

    #[Test]
    public function lookup_many_ignores_the_activities_it_cannot_classify(): void
    {
        // 0161 carries three classes and has no description here: it is
        // skipped, and it MUST NOT lower the result.
        $result = Decreto768Lookup::lookupMany(['6202', '0161', '5310']);

        $this->assertIsArray($result);
        $this->assertSame(4, $result['clase_riesgo_ul_num']);
        $this->assertSame('5310', $result['ciiu']);
    }

    #[Test]
    public function lookup_many_resolves_an_ambiguous_activity_by_its_description(): void
    {
        $result = Decreto768Lookup::lookupMany(
            ['6202', '0161'],
            ['0161' => 'Actividades de apoyo a la agricultura, incluye la fumigación y fertilización aérea.'],
        );

        $this->assertIsArray($result);
        $this->assertSame(5, $result['clase_riesgo_ul_num']);
        $this->assertSame('V', $result['clase_riesgo_ul_desc']);
    }

    #[Test]
    public function lookup_many_returns_null_when_no_activity_resolves(): void
    {
        $this->assertNull(Decreto768Lookup::lookupMany(['9999', '9998']));
        $this->assertNull(Decreto768Lookup::lookupMany([]));
    }

    #[Test]
    public function lookup_many_keeps_the_primary_when_it_is_the_highest(): void
    {
        $result = Decreto768Lookup::lookupMany(['5310', '6202']);

        $this->assertIsArray($result);
        $this->assertSame(4, $result['clase_riesgo_ul_num']);
        $this->assertSame('5310', $result['ciiu']);
    }

    #[Test]
    public function lookup_normalizes_the_socrata_letter_form(): void
    {
        // "S0111 ** ..." → the letter is the CIIU section, the digits the code.
        $result = Decreto768Lookup::lookup('S0111 ** Cultivo de cereales (excepto arroz)');

        $this->assertIsArray($result);
        $this->assertSame(2, $result['clase_riesgo_ul_num']);
    }

    #[Test]
    public function lookup_returns_null_for_an_unknown_code_instead_of_inferring(): void
    {
        // The old implementation inferred a class from the first digit of the
        // 4-digit code (0|1 → III, 2|3|4 → IV, else → I). The official table
        // contradicts that rule, so a code the Decreto does not list has no
        // class at all.
        $this->assertNull(Decreto768Lookup::lookup('9999'));
        $this->assertNull(Decreto768Lookup::lookup('1234'));
        $this->assertNull(Decreto768Lookup::lookup('0999'));
    }

    #[Test]
    public function lookup_returns_null_for_malformed_input(): void
    {
        $this->assertNull(Decreto768Lookup::lookup(''));
        $this->assertNull(Decreto768Lookup::lookup('ABCDE'));
        $this->assertNull(Decreto768Lookup::lookup('...'));
    }

    #[Test]
    public function lookup_does_not_override_the_risk_class_of_an_unrelated_code(): void
    {
        // 4620 carries class I (three activities) and class II (one activity).
        $this->assertNull(Decreto768Lookup::lookup('4620'));

        $result = Decreto768Lookup::lookup(
            '4620',
            'Comercio al por mayor de materias primas agropecuarias; animales vivos, incluye el '
            . 'comercio al por mayor de semillas y forrajes.'
        );

        $this->assertIsArray($result);
        $this->assertSame(2, $result['clase_riesgo_ul_num']);
    }
}
