<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks a role that means "NO ACCESS" instead of a kind of user.
 *
 * A user reaches the apps of the entity he is linked to (that is how a
 * client reaches the app of its brand). But not every user has to reach
 * every app: the commercial who does not work with Sailus must not see
 * it, even though the entity he is linked to has it contracted.
 *
 * The role marked here is the one the per-app menu offers as "Sin
 * acceso": assigned to a user in an app, it removes that app from his
 * reach. It is not a kind of user: it grants no permissions anywhere and
 * it never appears as the GLOBAL role of a user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->tinyInteger('es_bloqueo')->default(false)->after('nombre');
        });
    }

    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn('es_bloqueo');
        });
    }
};
