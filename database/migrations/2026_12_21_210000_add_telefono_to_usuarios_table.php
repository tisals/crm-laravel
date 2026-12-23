<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El telefono del usuario, para entrar con el.
 *
 * `usuarios` solo tenia el correo: la persona que no recuerda el correo
 * (o no quiere escribirlo) no podia entrar. El telefono se guarda en dos
 * columnas: tal como se escribe (para mostrarlo) y normalizado (para
 * buscarlo).
 *
 * La columna normalizada es UNICA: el telefono es un identificador de
 * entrada, y dos cuentas con el mismo telefono harian la entrada
 * ambigua.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usuarios', function (Blueprint $table) {
            $table->string('telefono', 30)->nullable()->after('email');
            $table->string('telefono_normalizado', 20)->nullable()->after('telefono');

            // Un telefono = una cuenta. Los NULLS se repiten (MySQL lo
            // permite en un indice unico), asi que los usuarios sin
            // telefono no se chocan entre si.
            $table->unique('telefono_normalizado', 'usuarios_telefono_normalizado_unique');
        });
    }

    public function down(): void
    {
        Schema::table('usuarios', function (Blueprint $table) {
            $table->dropUnique('usuarios_telefono_normalizado_unique');
            $table->dropColumn(['telefono', 'telefono_normalizado']);
        });
    }
};
