<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The registry's own state of the registration.
 *
 * A company that is not active in the registry (CANCELADA, "MATRICULA
 * NUEVA, CONSTITUCION POR TRASLADO"...) is still enriched: the CRM needs
 * to know it is gone, so it can deactivate it instead of losing effort on
 * it. The column is what tells the front which companies are dead.
 *
 * The column is in `entidad` (NOT a new table): the enrichment lives in
 * the entity's own columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('entidad', 'estado_registro')) {
            Schema::table('entidad', function (Blueprint $table) {
                $table->string('estado_registro', 64)->nullable()->after('fuente_enriquecimiento');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('entidad', 'estado_registro')) {
            Schema::table('entidad', function (Blueprint $table) {
                $table->dropColumn('estado_registro');
            });
        }
    }
};
