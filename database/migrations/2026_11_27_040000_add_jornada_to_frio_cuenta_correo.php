<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The rhythm of the sending window.
 *
 * The daily cap of an account (900) is not a batch that goes out at once
 * at the beginning of the day: it is a RATE that the working day
 * consumes. With an 8-hour window, 900 emails leave at a rate of about
 * 112/hour — one every ~32 seconds.
 *
 * The window and the rate are per account, because each tenant has its
 * own account and its own working hours.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('frio_cuenta_correo', 'jornada_inicio')) {
            Schema::table('frio_cuenta_correo', function (Blueprint $table) {
                // The hour the window opens (8 = 8:00).
                $table->unsignedTinyInteger('jornada_inicio')->default(8)->after('tope_diario');
                // The hour the window closes (16 = 16:00).
                $table->unsignedTinyInteger('jornada_fin')->default(16)->after('jornada_inicio');
                // The explicit rate (emails per hour). `null` means it is
                // derived from the cap and the length of the window.
                $table->unsignedInteger('envios_por_hora')->nullable()->after('jornada_fin');
            });
        }
    }

    public function down(): void
    {
        Schema::table('frio_cuenta_correo', function (Blueprint $table) {
            $table->dropColumn(['jornada_inicio', 'jornada_fin', 'envios_por_hora']);
        });
    }
};
