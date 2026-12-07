<?php

namespace Tests\Feature\Frio;

use App\Console\Commands\AplicarCopyVarianteCommand;
use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioPaso;
use App\Frio\Services\CopiaCampanaTis;
use App\Frio\Services\CopiaCampanaTisVariante;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The variant of the copy: the playbook applied to the cold campaign.
 *
 * Two things matter here: that the copy actually changes (with TWO versions
 * of the subject per step, so the two can be measured against each other) and
 * that the step of the permission does NOT change: it is the legal one, it
 * only goes to natural persons and it asks, it does not sell.
 */
class CopyVarianteTest extends TestCase
{
    use RefreshDatabase;

    private function campania(): FrioCampania
    {
        $campania = FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS-200',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'tope_diario' => 600,
            'activa' => true,
        ]);

        foreach (CopiaCampanaTis::pasos() as $datos) {
            FrioPaso::create($datos + [
                'campania_id' => $campania->id,
                'estado' => FrioPaso::ESTADO_APROBADO,
                'activo' => true,
                'copy_hash' => CopiaCampanaTis::hashDe($datos),
            ]);
        }

        return $campania;
    }

    #[Test]
    public function la_variante_deja_dos_asuntos_por_paso(): void
    {
        $campania = $this->campania();

        $this->artisan('crm:frio-copy-variante', ['campana' => 'TIS-200'])->assertSuccessful();

        $paso = FrioPaso::where('campania_id', $campania->id)->where('orden', 2)->first();

        $variante = collect(CopiaCampanaTisVariante::pasos())->firstWhere('orden', 2);

        $this->assertSame($variante['asunto'], $paso->asunto);
        $this->assertSame($variante['asunto_b'], $paso->asunto_b);
        $this->assertNotSame($paso->asunto, $paso->asunto_b, 'Las dos versiones de asunto tienen que ser distintas.');

        // And the body is the one of the playbook.
        $this->assertStringContainsString('una palabra', mb_strtolower($paso->cuerpo));
    }

    #[Test]
    public function sin_aprobar_los_pasos_quedan_en_borrador(): void
    {
        $campania = $this->campania();

        $this->artisan('crm:frio-copy-variante', ['campana' => 'TIS-200'])->assertSuccessful();

        $paso = FrioPaso::where('campania_id', $campania->id)->where('orden', 2)->first();

        $this->assertSame(FrioPaso::ESTADO_BORRADOR, $paso->estado);
        $this->assertFalse($paso->activo);
    }

    #[Test]
    public function con_aprobar_los_pasos_quedan_listos_para_enviar(): void
    {
        $campania = $this->campania();

        $this->artisan('crm:frio-copy-variante', ['campana' => 'TIS-200', '--aprobar' => true])
            ->assertSuccessful();

        $paso = FrioPaso::where('campania_id', $campania->id)->where('orden', 2)->first();

        $this->assertSame(FrioPaso::ESTADO_APROBADO, $paso->estado);
        $this->assertTrue($paso->activo);
    }

    #[Test]
    public function el_paso_de_permiso_no_se_toca(): void
    {
        $campania = $this->campania();

        $antes = FrioPaso::where('campania_id', $campania->id)->where('orden', 1)->first();
        $cuerpoAntes = $antes->cuerpo;

        $this->artisan('crm:frio-copy-variante', ['campana' => 'TIS-200', '--aprobar' => true])
            ->assertSuccessful();

        $despues = FrioPaso::where('campania_id', $campania->id)->where('orden', 1)->first();

        $this->assertSame($cuerpoAntes, $despues->cuerpo, 'El paso de permiso es el legal: no se toca.');
        $this->assertSame(FrioPaso::ESTADO_APROBADO, $despues->estado);
    }

    /**
     * EVERY message has to say WHY it is being sent.
     *
     * The legal basis (the company appears in the public registry of minimum
     * standards, and the treatment of its contact's personal data) is the
     * informed consent: it has to travel with every message, not only with
     * the one that asks for the permission or with the last one. A campaign
     * whose middle messages arrive without it sends them without the
     * recipient knowing why.
     */
    #[Test]
    public function todos_los_pasos_de_las_dos_copias_traen_el_aviso_legal(): void
    {
        foreach ([CopiaCampanaTis::class, CopiaCampanaTisVariante::class] as $servicio) {
            $pasos = $servicio::pasos();

            $this->assertCount(5, $pasos, $servicio.' deberia tener los cinco pasos de la serie.');

            foreach ($pasos as $paso) {
                $this->assertStringContainsString(
                    'aparece en el registro público de autoevaluación',
                    $paso['cuerpo'],
                    'El paso '.$paso['orden'].' de '.$servicio.' no explica por que recibe este mensaje.'
                );

                $this->assertStringContainsString(
                    'trata sus datos personales',
                    $paso['cuerpo'],
                    'El paso '.$paso['orden'].' de '.$servicio.' no avisa del tratamiento de sus datos.'
                );

                // Quien trata los datos personales es el que envia el
                // mensaje, no la empresa que aparece en el registro.
                $this->assertStringContainsString(
                    'Tecnoinnsoft trata sus datos personales',
                    $paso['cuerpo'],
                    'El paso '.$paso['orden'].' de '.$servicio.' le endosa el tratamiento de datos a la empresa.'
                );

                // Y el remitente va UNA vez (se duplico al pegar el aviso).
                $this->assertSame(
                    1,
                    substr_count($paso['cuerpo'], 'Remitente:'),
                    'El paso '.$paso['orden'].' de '.$servicio.' repite el Remitente.'
                );
            }
        }
    }
}
