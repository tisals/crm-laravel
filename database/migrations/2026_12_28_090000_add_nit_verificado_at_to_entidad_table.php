<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La revision humana de un NIT repetido.
 *
 * Dos fichas con el mismo NIT del registro son, casi siempre, la misma
 * empresa: una de las dos se fusiona. Cuando un humano revisa el par y
 * decide que NO son la misma (el caso raro: la marca y su sociedad, que
 * comparten el NIT de la sociedad), el par queda marcado en las DOS
 * fichas: `nit_verificado_at` es la fecha de esa revision.
 *
 * Con la marca, el par sale del filtro de duplicados y no vuelve a
 * pedirle a un humano la misma decision.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entidad', function (Blueprint $table): void {
            if (! Schema::hasColumn('entidad', 'nit_verificado_at')) {
                $table->timestamp('nit_verificado_at')
                    ->nullable()
                    ->after('enriquecido_at')
                    ->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('entidad', function (Blueprint $table): void {
            if (Schema::hasColumn('entidad', 'nit_verificado_at')) {
                $table->dropIndex(['nit_verificado_at']);
                $table->dropColumn('nit_verificado_at');
            }
        });
    }
};
