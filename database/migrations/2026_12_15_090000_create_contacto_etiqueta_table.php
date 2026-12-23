<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Las etiquetas de un contacto.
     *
     * La palabra que responde la base (Captar, Contestar, Seguimiento o
     * Presupuestos) se coloca a mano, leyendo el buzon: sin esta tabla la
     * respuesta se pierde y la campana no puede segmentar a quien dijo
     * "Contestar" de quien dijo "Captar".
     */
    public function up(): void
    {
        if (! Schema::hasTable('contacto_etiqueta')) {
            Schema::create('contacto_etiqueta', function (Blueprint $table) {
                $table->id();
                $table->foreignId('contacto_id')->constrained('contacto')->cascadeOnDelete();
                $table->foreignId('etiqueta_id')->constrained('etiquetas')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['contacto_id', 'etiqueta_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('contacto_etiqueta');
    }
};
