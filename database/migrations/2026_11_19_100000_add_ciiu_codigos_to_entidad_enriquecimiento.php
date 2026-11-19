<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `complementar-entidad` — multiple economic activities per company.
 *
 * A company can register up to FOUR economic activities (primary,
 * secondary, third and fourth). The `ciiu_codigo` column keeps the PRIMARY
 * one (the company's main activity, the one the economic sector follows);
 * this column stores the WHOLE list, so the risk class can be resolved
 * against every registered activity (the Decreto 768/2022 classifies each
 * activity, and the level that applies to the employer is the highest risk
 * among them).
 *
 * The migration is idempotent — running it twice on the same schema
 * is a no-op (`hasColumn()` guard).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('entidad_enriquecimiento')) {
            return;
        }

        if (Schema::hasColumn('entidad_enriquecimiento', 'ciiu_codigos')) {
            return;
        }

        Schema::table('entidad_enriquecimiento', function (Blueprint $table) {
            // JSON array of 4-digit CIIU codes, primary first.
            $table->json('ciiu_codigos')->nullable()->after('ciiu_codigo');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('entidad_enriquecimiento')) {
            return;
        }

        if (! Schema::hasColumn('entidad_enriquecimiento', 'ciiu_codigos')) {
            return;
        }

        Schema::table('entidad_enriquecimiento', function (Blueprint $table) {
            $table->dropColumn('ciiu_codigos');
        });
    }
};
