<?php

namespace Tests\Feature\API;

use App\Domain\Repositories\EntidadRepositoryInterface;
use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The entity list query eager-loads relations to avoid N+1.
 *
 * Every eager load must be a REAL relation of the model: the annex
 * table (`entidad_enriquecimiento`) was dropped when the enrichment
 * moved into the entity's own columns, and the eager load that read it
 * stayed behind. Nothing caught it because the listing tests create no
 * entities: with an empty result set nothing is hydrated, the relation
 * never resolves, and the endpoint answers 200 while it is broken in
 * production (2.439 rows → hydration → "Call to undefined relationship").
 *
 * This test asserts the contract directly: every eager load resolves.
 */
class EntidadListQueryRelationsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function every_eager_load_of_the_list_query_is_a_real_relation(): void
    {
        $repository = $this->app->make(EntidadRepositoryInterface::class);

        $method = new ReflectionMethod($repository, 'newQuery');
        $method->setAccessible(true);

        /** @var \Illuminate\Database\Eloquent\Builder $query */
        $query = $method->invoke($repository);

        $model = new Entidad;
        $eagerLoads = array_keys($query->getEagerLoads());

        $this->assertNotEmpty($eagerLoads, 'the listing still eager-loads something');

        foreach ($eagerLoads as $relation) {
            $this->assertTrue(
                method_exists($model, $relation),
                "the listing eager-loads [{$relation}], which is not a relation of ".
                Entidad::class.' — the endpoint answers 500 as soon as there is a row.'
            );
        }
    }

    #[Test]
    public function the_list_query_does_not_eager_load_the_dropped_annex_relation(): void
    {
        $repository = $this->app->make(EntidadRepositoryInterface::class);

        $method = new ReflectionMethod($repository, 'newQuery');
        $method->setAccessible(true);

        $query = $method->invoke($repository);

        $this->assertArrayNotHasKey(
            'enriquecimiento',
            $query->getEagerLoads(),
            'the annex table is gone: the enrichment lives in the entity columns.'
        );
    }
}
