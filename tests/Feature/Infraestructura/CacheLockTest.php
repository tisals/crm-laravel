<?php

namespace Tests\Feature\Infraestructura;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The locks of the scheduler live in the `cache` table.
 *
 * Laravel 10+ keeps the ATOMIC locks in the `cache` table itself, with an
 * `owner` column. This project was created with the old schema (the
 * `0001_01_01_000001_create_cache_table` migration: `key`, `value`,
 * `expiration`, plus a separate `cache_locks` table), so the insert of the
 * lock fails with "Unknown column 'owner'" and `withoutOverlapping()`
 * answers "the mutex exists" forever: **every scheduled task with a mutex
 * is silently skipped** — the engine of the cold campaigns among them. The
 * scheduler does not say anything: it just says "No scheduled commands are
 * ready to run".
 */
class CacheLockTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The locks of the scheduler only live in the DATABASE store: the
        // suite forces `CACHE_STORE=array`, and with the array store the
        // test would pass without ever touching the table that is broken
        // in production.
        config(['cache.default' => 'database']);
    }

    #[Test]
    public function la_tabla_cache_tiene_la_columna_del_dueno(): void
    {
        $this->assertTrue(
            Schema::hasColumn('cache', 'owner'),
            'La tabla cache no tiene la columna owner: los locks de Laravel fallan y el scheduler se salta las tareas con mutex.'
        );
    }

    #[Test]
    public function la_columna_del_valor_admite_null(): void
    {
        // The row of a lock carries the key, the owner and the expiration,
        // and NO value: with `value` NOT NULL the insert of the lock fails
        // and the mutex can never be taken.
        $nullable = DB::table('information_schema.columns')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', 'cache')
            ->where('column_name', 'value')
            ->value('is_nullable');

        $this->assertSame('YES', $nullable, 'La columna value de la cache no admite null: el lock no se puede insertar.');
    }

    #[Test]
    public function el_lock_de_la_cache_se_puede_tomar_y_soltar(): void
    {
        $lock = Cache::lock('prueba-del-lock', 60);

        $this->assertTrue($lock->acquire(), 'El lock no se pudo tomar.');

        $lock->release();
    }
}
