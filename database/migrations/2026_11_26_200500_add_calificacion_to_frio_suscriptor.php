<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The autoevaluation of the company, on the subscriber.
 *
 * The copy says "su autoevaluación dio 47,5 %" and "usted está en
 * moderado": those numbers come from the SG-SST register of the base, and
 * the entity does not carry them (they are not part of the company's
 * public registry data). So they travel with the subscriber, which is the
 * row that knows who is being written to.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('frio_suscriptor', 'calificacion')) {
            Schema::table('frio_suscriptor', function (Blueprint $table) {
                $table->decimal('calificacion', 5, 2)->nullable()->after('banda');
            });
        }

        if (! Schema::hasColumn('frio_suscriptor', 'semaforo')) {
            Schema::table('frio_suscriptor', function (Blueprint $table) {
                $table->string('semaforo', 20)->nullable()->after('calificacion');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('frio_suscriptor', 'semaforo')) {
            Schema::table('frio_suscriptor', function (Blueprint $table) {
                $table->dropColumn('semaforo');
            });
        }

        if (Schema::hasColumn('frio_suscriptor', 'calificacion')) {
            Schema::table('frio_suscriptor', function (Blueprint $table) {
                $table->dropColumn('calificacion');
            });
        }
    }
};
