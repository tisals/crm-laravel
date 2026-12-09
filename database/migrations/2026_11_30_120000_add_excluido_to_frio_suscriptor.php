<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A subscriber that is not to be written to (for now).
 *
 * The pilot and the big campaign share the same fifty companies: the
 * pilot needs its own campaign (its own audience, its own metrics) and
 * the big one keeps all eight thousand. So the fifty are in BOTH, and
 * without a mark the day the big campaign is activated those fifty
 * companies would receive the pilot's email AND the big campaign's one.
 *
 * `excluido` says "do not write to this one here, and here is why". It
 * is not a suppression: the subscriber is still part of the audience and
 * comes back when the mark is lifted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('frio_suscriptor', 'excluido')) {
            Schema::table('frio_suscriptor', function (Blueprint $table) {
                $table->boolean('excluido')->default(false)->after('estado');
                // Why it is excluded: "piloto TIS-PILOTO", "ya recibio el
                // piloto", whatever the person needs to read in a year.
                $table->string('excluido_motivo', 160)->nullable()->after('excluido');
            });
        }
    }

    public function down(): void
    {
        Schema::table('frio_suscriptor', function (Blueprint $table) {
            $table->dropColumn(['excluido', 'excluido_motivo']);
        });
    }
};
