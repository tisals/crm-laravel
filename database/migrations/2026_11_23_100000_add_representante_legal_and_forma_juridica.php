<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `complementar-entidad` — the legal representative and the legal form.
 *
 * Two additions, no new table:
 *
 *   1. `entidad` carries the company's legal form and acronym
 *      (`sigla`, `tipo_sociedad`, `organizacion_juridica`). They come in
 *      the same registry row the enrichment already downloads, so they cost
 *      nothing extra, and they are ~100% populated (the acronym only in
 *      9,5%).
 *
 *   2. The legal representative is a PERSON, and the CRM already has two
 *      tables for that: `personas` (the person, with their identity and
 *      contact data) and `contacto` (the person in the context of a
 *      company). `contacto.persona_id` links them — until now the contact
 *      rows carried only the name, with no way back to the person.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('entidad')) {
            $this->addColumn('entidad', 'sigla', 'varchar(100) NULL');
            $this->addColumn('entidad', 'tipo_sociedad', 'varchar(64) NULL');
            $this->addColumn('entidad', 'organizacion_juridica', 'varchar(128) NULL');
        }

        if (Schema::hasTable('contacto')) {
            $this->addColumn('contacto', 'persona_id', 'bigint unsigned NULL');

            if (! $this->hasIndex('contacto', 'contacto_persona_id_index')) {
                DB::statement('ALTER TABLE `contacto` ADD INDEX `contacto_persona_id_index` (`persona_id`)');
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('entidad')) {
            foreach (['sigla', 'tipo_sociedad', 'organizacion_juridica'] as $column) {
                if (Schema::hasColumn('entidad', $column)) {
                    Schema::table('entidad', function (Blueprint $table) use ($column) {
                        $table->dropColumn($column);
                    });
                }
            }
        }

        if (Schema::hasTable('contacto') && Schema::hasColumn('contacto', 'persona_id')) {
            Schema::table('contacto', function (Blueprint $table) {
                $table->dropColumn('persona_id');
            });
        }
    }

    /**
     * Add a column when it is not there yet (idempotent).
     */
    private function addColumn(string $table, string $column, string $type): void
    {
        if (Schema::hasColumn($table, $column)) {
            return;
        }

        DB::statement(sprintf('ALTER TABLE `%s` ADD COLUMN `%s` %s', $table, $column, $type));
    }

    /**
     * Whether the given index already exists on the table.
     */
    private function hasIndex(string $table, string $index): bool
    {
        return DB::selectOne(
            'SELECT 1 FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1',
            [$table, $index]
        ) !== null;
    }
};
