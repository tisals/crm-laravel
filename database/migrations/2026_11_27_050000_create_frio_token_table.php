<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The tokens of the tracking links.
 *
 * They used to be the encrypted payload (subscriber, step and kind) written
 * straight into the URL: a 400 character link that the recipient sees as the
 * text of the link in the body of the email. A random token of 24 characters
 * is the same thing with a readable size.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('frio_token', function (Blueprint $table) {
            $table->id();
            $table->string('token', 32)->unique();
            $table->foreignId('suscriptor_id')->constrained('frio_suscriptor')->cascadeOnDelete();
            $table->unsignedBigInteger('paso_id')->nullable();
            $table->string('tipo', 20);
            $table->timestamps();

            // One token per subscriber, kind and step: rendering the same
            // message twice (the preview, a retry) reuses it instead of
            // filling the table.
            $table->index(['suscriptor_id', 'tipo', 'paso_id'], 'frio_token_suscriptor_tipo_paso');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('frio_token');
    }
};
