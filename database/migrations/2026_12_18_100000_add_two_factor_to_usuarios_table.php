<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El segundo factor por correo.
 *
 * `two_factor_enabled` dice si el usuario lo tiene prendido;
 * `two_factor_email` es a donde llega el codigo (vacio = su propio correo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usuarios', function (Blueprint $table) {
            $table->boolean('two_factor_enabled')->default(false)->after('estado');
            $table->string('two_factor_email')->nullable()->after('two_factor_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('usuarios', function (Blueprint $table) {
            $table->dropColumn(['two_factor_enabled', 'two_factor_email']);
        });
    }
};
