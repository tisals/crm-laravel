<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The sending plan of a campaign: how fast its steps go out.
     *
     * The wait between steps lived in each step (`frio_paso.espera_dias`),
     * so a pilot that had to close in days instead of weeks needed the
     * sequence rewritten by hand. The plan belongs to the CAMPAIGN: it says
     * how many working days between its steps and in which date the first
     * step that still has people waiting goes out. From that anchor the
     * steps follow one working day at a time (the weekend is skipped, it
     * never counts).
     *
     * With the three columns empty the campaign keeps the rhythm it always
     * had: the wait of each step.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('frio_campania', 'intervalo_dias')) {
            Schema::table('frio_campania', function (Blueprint $table) {
                // Working days between the steps of THIS campaign.
                $table->unsignedSmallInteger('intervalo_dias')->nullable()->after('tope_diario');
                // The date of the anchor step (the first one with people waiting).
                $table->date('plan_fecha_inicio')->nullable()->after('intervalo_dias');
                // The order of the anchor step inside the sequence.
                $table->unsignedTinyInteger('plan_orden_inicio')->nullable()->after('plan_fecha_inicio');
            });
        }
    }

    public function down(): void
    {
        Schema::table('frio_campania', function (Blueprint $table) {
            $table->dropColumn(['intervalo_dias', 'plan_fecha_inicio', 'plan_orden_inicio']);
        });
    }
};
