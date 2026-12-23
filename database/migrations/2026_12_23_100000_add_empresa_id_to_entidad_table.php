<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La marca de una empresa.
 *
 * Una marca (Deseguridad.net) y su sociedad (Tecnoinnsoft SAS BIC) son
 * dos empresas DISTINTAS en el directorio: la marca tiene sus contactos,
 * sus oportunidades y su propia ficha. Pero la marca NO tiene NIT: el
 * NIT es el de la sociedad.
 *
 * Con esta relacion (la misma tabla, una FK a si misma) el CRM puede
 * decir "esta marca pertenece a esta empresa" y, con eso, resolver de
 * que empresa son los clientes del programa sin duplicar el NIT.
 *
 * `empresa_id` es NULL en una empresa que no es marca de nadie (el caso
 * normal: el 99% del directorio).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entidad', function (Blueprint $table): void {
            if (! Schema::hasColumn('entidad', 'empresa_id')) {
                $table->unsignedBigInteger('empresa_id')->nullable()->after('nombre_comercial')->index();
                $table->foreign('empresa_id')->references('id')->on('entidad')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('entidad', function (Blueprint $table): void {
            if (Schema::hasColumn('entidad', 'empresa_id')) {
                $table->dropForeign(['empresa_id']);
                $table->dropColumn('empresa_id');
            }
        });
    }
};
