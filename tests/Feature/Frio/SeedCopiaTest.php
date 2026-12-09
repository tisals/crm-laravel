<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioPaso;
use App\Frio\Services\CopiaCampanaTis;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The seed and the copy that a human rewrote.
 *
 * The copy of a step is DATA: it is edited by hand from the review screen
 * and approved there. The seed command writes the copy of the repository
 * into the database, and it must not overwrite what a human wrote: the
 * person who edited it knew why, and the seed does not.
 */
class SeedCopiaTest extends TestCase
{
    use RefreshDatabase;

    private function campania(): FrioCampania
    {
        return FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'tope_diario' => 900,
            'activa' => false,
        ]);
    }

    #[Test]
    public function el_seed_crea_los_cinco_pasos(): void
    {
        $this->artisan('crm:frio-seed-tis')->assertSuccessful();

        $campania = FrioCampania::where('codigo', 'TIS')->first();

        $this->assertSame(5, FrioPaso::where('campania_id', $campania->id)->count());
        $this->assertSame(
            [1, 2, 3, 4, 5],
            FrioPaso::where('campania_id', $campania->id)->orderBy('orden')->pluck('orden')->all(),
        );
    }

    #[Test]
    public function el_seed_no_pisa_una_copia_editada_a_mano(): void
    {
        $this->artisan('crm:frio-seed-tis')->assertSuccessful();

        $campania = FrioCampania::where('codigo', 'TIS')->first();
        $paso = FrioPaso::where('campania_id', $campania->id)->where('orden', 2)->first();

        // What the reviewer wrote from the screen.
        $paso->update([
            'asunto' => 'El asunto que escribio una persona',
            'cuerpo' => 'El cuerpo que escribio una persona',
        ]);

        $this->artisan('crm:frio-seed-tis')->assertSuccessful();

        $paso->refresh();

        $this->assertSame('El asunto que escribio una persona', $paso->asunto);
        $this->assertSame('El cuerpo que escribio una persona', $paso->cuerpo);
    }

    #[Test]
    public function con_forzar_el_seed_reemplaza_la_copia_editada(): void
    {
        $this->artisan('crm:frio-seed-tis')->assertSuccessful();

        $campania = FrioCampania::where('codigo', 'TIS')->first();
        $paso = FrioPaso::where('campania_id', $campania->id)->where('orden', 2)->first();

        $paso->update([
            'asunto' => 'El asunto que escribio una persona',
            'cuerpo' => 'El cuerpo que escribio una persona',
        ]);

        $this->artisan('crm:frio-seed-tis', ['--forzar' => true])->assertSuccessful();

        $paso->refresh();

        $original = collect(CopiaCampanaTis::pasos())->firstWhere('orden', 2);

        $this->assertSame($original['asunto'], $paso->asunto);
        $this->assertSame($original['cuerpo'], $paso->cuerpo);
    }

    #[Test]
    public function el_seed_es_idempotente(): void
    {
        $this->artisan('crm:frio-seed-tis')->assertSuccessful();
        $this->artisan('crm:frio-seed-tis')->assertSuccessful();

        $campania = FrioCampania::where('codigo', 'TIS')->first();

        // Running it twice does not create a second set of steps.
        $this->assertSame(5, FrioPaso::where('campania_id', $campania->id)->count());
    }
}
