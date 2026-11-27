<?php

namespace Tests\Feature\Frio;

use App\Frio\Services\CalendarioLaboralService;
use App\Models\Festivo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The work calendar of Colombia.
 *
 * The engine does not count Saturdays, Sundays or holidays as working
 * days: not for the wait of a step, not for the cap of an account, not
 * for the rotation and not for the window of the day.
 */
class CalendarioLaboralTest extends TestCase
{
    use RefreshDatabase;

    private CalendarioLaboralService $calendario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->calendario = app(CalendarioLaboralService::class);
    }

    #[Test]
    public function el_sabado_y_el_domingo_no_son_dias_habiles(): void
    {
        // 2026-11-28 is a Saturday, 2026-11-29 is a Sunday.
        $this->assertFalse($this->calendario->esHabil(now()->parse('2026-11-28 00:00:00', 'America/Bogota')));
        $this->assertFalse($this->calendario->esHabil(now()->parse('2026-11-29')));

        // 2026-11-27 is a Friday.
        $this->assertTrue($this->calendario->esHabil(now()->parse('2026-11-27 00:00:00', 'America/Bogota')));
    }

    #[Test]
    public function un_festivo_no_es_dia_habil(): void
    {
        Festivo::create([
            'fecha' => '2026-11-27',
            'nombre' => 'Un festivo de prueba',
            'pais' => 'CO',
            'tipo' => 'fijo',
        ]);

        $this->assertTrue($this->calendario->esFestivo(now()->parse('2026-11-27 00:00:00', 'America/Bogota')));
        $this->assertFalse($this->calendario->esHabil(now()->parse('2026-11-27 00:00:00', 'America/Bogota')));
    }

    #[Test]
    public function la_espera_de_un_paso_cuenta_dias_habiles_y_no_de_calendario(): void
    {
        // Friday + 1 working day = Monday (the weekend does not count).
        $resultado = $this->calendario->sumarHabiles(now()->parse('2026-11-27 00:00:00', 'America/Bogota'), 1);

        $this->assertSame('2026-11-30', $resultado->toDateString());

        // Friday + 2 working days = Tuesday.
        $resultado = $this->calendario->sumarHabiles(now()->parse('2026-11-27 00:00:00', 'America/Bogota'), 2);

        $this->assertSame('2026-12-01', $resultado->toDateString());
    }

    #[Test]
    public function la_espera_que_cae_en_festivo_se_mueve_al_siguiente_dia_habil(): void
    {
        // 2026-11-30 is a Monday: make it a holiday.
        Festivo::create([
            'fecha' => '2026-11-30',
            'nombre' => 'Un festivo de prueba',
            'pais' => 'CO',
            'tipo' => 'fijo',
        ]);

        // Friday + 1 working day would be Monday, but Monday is a holiday:
        // it becomes Tuesday.
        $resultado = $this->calendario->sumarHabiles(now()->parse('2026-11-27 00:00:00', 'America/Bogota'), 1);

        $this->assertSame('2026-12-01', $resultado->toDateString());
    }

    #[Test]
    public function el_siguiente_dia_habil_de_un_sabado_es_el_lunes(): void
    {
        $resultado = $this->calendario->siguienteHabil(now()->parse('2026-11-28 00:00:00', 'America/Bogota'));

        $this->assertSame('2026-11-30', $resultado->toDateString());
    }

    #[Test]
    public function cuenta_los_dias_habiles_entre_dos_fechas(): void
    {
        // Monday 2026-11-23 to Monday 2026-11-30: 5 working days.
        $dias = $this->calendario->diasHabiles(
            now()->parse('2026-11-23 00:00:00', 'America/Bogota'),
            now()->parse('2026-11-30 00:00:00', 'America/Bogota'),
        );

        $this->assertSame(5, $dias);
    }

    #[Test]
    public function el_calendario_de_colombia_tiene_los_festivos_oficiales_de_2026(): void
    {
        $this->artisan('crm:frio-calendario', ['--anio' => 2026])->assertSuccessful();

        $festivos = Festivo::where('pais', 'CO')->orderBy('fecha')->pluck('nombre', 'fecha');

        $this->assertCount(19, $festivos);

        // The fixed ones.
        $this->assertTrue($festivos->has('2026-01-01'));
        $this->assertTrue($festivos->has('2026-05-01'));
        $this->assertTrue($festivos->has('2026-07-20'));
        $this->assertTrue($festivos->has('2026-08-07'));
        $this->assertTrue($festivos->has('2026-12-25'));

        // The ones moved to the first Monday (the Ley Emiliani).
        $this->assertTrue($festivos->has('2026-01-12'), 'Epifanía: el primer lunes desde el 6 de enero.');
        $this->assertTrue($festivos->has('2026-03-23'), 'San José: el primer lunes desde el 19 de marzo.');
        $this->assertTrue($festivos->has('2026-06-29'), 'San Pedro y San Pablo.');
        $this->assertTrue($festivos->has('2026-07-13'), 'Chiquinquirá: el primer lunes desde el 9 de julio.');
        $this->assertTrue($festivos->has('2026-08-17'), 'Asunción de la Virgen.');
        $this->assertTrue($festivos->has('2026-10-12'), 'Diversidad Étnica.');
        $this->assertTrue($festivos->has('2026-11-02'), 'Todos los Santos.');
        $this->assertTrue($festivos->has('2026-11-16'), 'Independencia de Cartagena.');

        // Holy Week (Easter 2026 was April 5).
        $this->assertTrue($festivos->has('2026-04-02'), 'Jueves Santo.');
        $this->assertTrue($festivos->has('2026-04-03'), 'Viernes Santo.');

        // The Mondays that follow Easter.
        $this->assertTrue($festivos->has('2026-05-18'), 'Ascensión.');
        $this->assertTrue($festivos->has('2026-06-08'), 'Corpus Christi.');
        $this->assertTrue($festivos->has('2026-06-15'), 'Sagrado Corazón.');

        // Every moved holiday is a Monday.
        $trasladados = Festivo::where('tipo', 'trasladado')->get();

        foreach ($trasladados as $festivo) {
            $this->assertSame(
                'Monday',
                $festivo->fecha->format('l'),
                "{$festivo->nombre} no cayó en lunes: {$festivo->fecha->toDateString()}."
            );
        }
    }

    #[Test]
    public function el_calendario_de_2027_deriva_las_fechas_de_la_pascua(): void
    {
        $this->artisan('crm:frio-calendario', ['--anio' => 2027])->assertSuccessful();

        $festivos = Festivo::where('pais', 'CO')->pluck('nombre', 'fecha');

        // Easter 2027 was March 28.
        $this->assertTrue($festivos->has('2027-03-25'), 'Jueves Santo.');
        $this->assertTrue($festivos->has('2027-03-26'), 'Viernes Santo.');
        $this->assertTrue($festivos->has('2027-05-10'), 'Ascensión.');
        $this->assertTrue($festivos->has('2027-05-31'), 'Corpus Christi.');
        $this->assertTrue($festivos->has('2027-06-07'), 'Sagrado Corazón.');

        // The moved ones of 2027.
        $this->assertTrue($festivos->has('2027-01-11'), 'Epifanía.');
        $this->assertTrue($festivos->has('2027-03-22'), 'San José.');
        $this->assertTrue($festivos->has('2027-07-05'), 'San Pedro y San Pablo.');
        $this->assertTrue($festivos->has('2027-11-01'), 'Todos los Santos.');
        $this->assertTrue($festivos->has('2027-11-15'), 'Independencia de Cartagena.');
    }
}
