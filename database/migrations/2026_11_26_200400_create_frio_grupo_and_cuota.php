<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The engine of the cold campaigns: groups, daily quota and rotation.
 *
 * Three things the plan needs and that did not exist:
 *
 *   - `frio_grupo`: a cohort of contacts that ENTERS the sequence together.
 *     Each step of the sequence is relative to the group's start (day 0,
 *     2, 5, 7, 9), so the whole group moves with the same rhythm. Two
 *     groups work in parallel and, when they finish, the next one starts.
 *
 *   - `frio_envio_diario`: how many emails each account sent each day. The
 *     cap (900/day for a Hostinger plan that allows 1.000) is per ACCOUNT,
 *     and each tenant has its own account, so the cap is per tenant.
 *
 *   - `frio_cuenta_correo.tope_diario` + `rotacion`: the cap of the
 *     account and its slot in the rotation. The plan alternates the
 *     accounts (day 0 the first, day 1 the second, day 2 the first again),
 *     so an account only sends on the days of its slot.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('frio_grupo')) {
            Schema::create('frio_grupo', function (Blueprint $table) {
                $table->bigIncrements('id');

                $table->unsignedBigInteger('campania_id');

                // The number of the group inside the campaign (1, 2, 3…).
                $table->unsignedInteger('numero');

                // Day 0 of the group: every step is relative to this date.
                $table->date('inicio_at');

                // 'activo' | 'cerrado' | 'pausado'.
                $table->string('estado', 20)->default('activo');

                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();

                $table->timestamps();

                $table->foreign('campania_id', 'frio_grupo_campania_id_foreign')
                    ->references('id')->on('frio_campania')
                    ->onDelete('cascade')->onUpdate('cascade');

                $table->unique(['campania_id', 'numero'], 'frio_grupo_campania_id_numero_unique');
            });
        }

        if (! Schema::hasColumn('frio_suscriptor', 'grupo_id')) {
            Schema::table('frio_suscriptor', function (Blueprint $table) {
                $table->unsignedBigInteger('grupo_id')->nullable()->after('campania_id');
            });
        }

        if (! Schema::hasColumn('frio_cuenta_correo', 'tope_diario')) {
            Schema::table('frio_cuenta_correo', function (Blueprint $table) {
                $table->unsignedInteger('tope_diario')->default(900)->after('puerto');
            });
        }

        if (! Schema::hasColumn('frio_cuenta_correo', 'rotacion')) {
            Schema::table('frio_cuenta_correo', function (Blueprint $table) {
                // The slot of the account in the rotation: it sends on the
                // days where (day number % number of accounts) = rotacion.
                $table->unsignedSmallInteger('rotacion')->default(0)->after('tope_diario');
            });
        }

        if (! Schema::hasTable('frio_envio_diario')) {
            Schema::create('frio_envio_diario', function (Blueprint $table) {
                $table->bigIncrements('id');

                $table->unsignedBigInteger('cuenta_correo_id');
                $table->date('fecha');
                $table->unsignedInteger('enviados')->default(0);

                $table->timestamps();

                $table->foreign('cuenta_correo_id', 'frio_envio_diario_cuenta_correo_id_foreign')
                    ->references('id')->on('frio_cuenta_correo')
                    ->onDelete('cascade')->onUpdate('cascade');

                $table->unique(['cuenta_correo_id', 'fecha'], 'frio_envio_diario_cuenta_correo_id_fecha_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('frio_envio_diario');

        if (Schema::hasColumn('frio_suscriptor', 'grupo_id')) {
            Schema::table('frio_suscriptor', function (Blueprint $table) {
                $table->dropColumn('grupo_id');
            });
        }

        if (Schema::hasColumn('frio_cuenta_correo', 'rotacion')) {
            Schema::table('frio_cuenta_correo', function (Blueprint $table) {
                $table->dropColumn('rotacion');
            });
        }

        if (Schema::hasColumn('frio_cuenta_correo', 'tope_diario')) {
            Schema::table('frio_cuenta_correo', function (Blueprint $table) {
                $table->dropColumn('tope_diario');
            });
        }

        Schema::dropIfExists('frio_grupo');
    }
};
