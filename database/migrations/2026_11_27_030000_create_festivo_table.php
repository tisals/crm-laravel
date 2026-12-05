<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The work calendar: the days that are NOT working days.
 *
 * The engine of the cold campaigns does not count Saturdays, Sundays or
 * holidays as working days: not for the wait of a step, not for the daily
 * cap of an account, not for the rotation of the accounts and not for the
 * window of the day.
 *
 * The calendar is DATA, not code: the official calendar of Colombia
 * changes every year (the Ley Emiliani moves some holidays to the first
 * Monday, Holy Week follows Easter), so the dates live in a table that
 * `crm:frio-calendario` fills and that anyone can correct.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('festivo')) {
            Schema::create('festivo', function (Blueprint $table) {
                $table->id();
                $table->date('fecha')->index();
                $table->string('nombre', 120);
                $table->string('pais', 8)->default('CO')->index();
                // 'fijo' (fixed date), 'trasladado' (first Monday on or
                // after), 'pascua' (the ones that follow Easter).
                $table->string('tipo', 20)->default('fijo');
                $table->timestamps();

                $table->unique(['fecha', 'pais']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('festivo');
    }
};
