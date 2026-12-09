<?php

namespace Database\Factories;

use App\Models\Ciudad;
use App\Models\Entidad;
use Illuminate\Database\Eloquent\Factories\Factory;

class EntidadFactory extends Factory
{
    protected $model = Entidad::class;

    public function definition(): array
    {
        return [
            'tipo_persona' => fake()->randomElement(['Natural', 'Juridica']),
            'tipo_id' => fake()->randomElement(['NIT', 'CC', 'CE']),
            'identificacion' => fake()->unique()->numerify('##########'),
            'nombre' => fake()->company(),
            'nombre_comercial' => fake()->optional(0.6)->company(),
            'direccion' => fake()->address(),
            'ciudad_cod' => $this->medellin(),
            'estado' => 'Activo',
        ];
    }

    /**
     * The city of the entity: Medellin, and it is CREATED if it does not
     * exist.
     *
     * `entidad.ciudad_cod` has a foreign key to `ciudades`, and the test
     * database has that table empty (`RefreshDatabase` wipes it, and no
     * seeder runs). Without the city, EVERY test that created an entity
     * with this factory died with "Cannot add or update a child row".
     */
    private function medellin(): string
    {
        Ciudad::firstOrCreate(
            ['cod_municipio' => '05001'],
            ['nombre' => 'Medellín', 'departamento' => 'Antioquia'],
        );

        return '05001';
    }
}
