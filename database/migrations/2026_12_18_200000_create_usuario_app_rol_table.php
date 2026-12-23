<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The role a user holds IN AN APP.
 *
 * A user has ONE global role in the CRM (Comercial, Cliente, ...) and, in
 * each app he reaches, the role he holds THERE. They are not the same
 * thing: Patricia Moreno is a Comercial in the CRM and the administrator
 * of Vesta.
 *
 * The relation is N:M between users and apps: one user, many apps, one
 * role in each. The role is one of the `roles` of the house (the same
 * catalog), and each app declares in `config/alcance.php` which of them
 * are ITS administrators.
 *
 * The scoped PERMISSIONS (`usuario_app_permisos`) stay as they were: they
 * are the fine-grained grants inside an app. The role says WHO the user
 * is there; the permissions say WHAT he can do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usuario_app_rol', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('usuario_id');
            $table->unsignedBigInteger('app_id');
            $table->unsignedBigInteger('rol_id');

            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            // One role per (user, app): the relation is N:M, not 1:N.
            $table->unique(['usuario_id', 'app_id'], 'usuario_app_rol_unique');

            $table->foreign('usuario_id')->references('id')->on('usuarios')->cascadeOnDelete();
            $table->foreign('app_id')->references('id')->on('apps')->cascadeOnDelete();
            $table->foreign('rol_id')->references('id')->on('roles')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usuario_app_rol');
    }
};
