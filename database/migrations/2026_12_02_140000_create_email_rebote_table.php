<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The mailboxes that do not exist.
 *
 * A cold campaign writes to addresses that came from a spreadsheet of
 * public records, and some of them are dead: the mailbox does not exist
 * (550-5.1.1) or the server refuses it (550 5.4.1). The bounce arrives
 * by EMAIL, to the sender's inbox, and nothing in the CRM knew about it:
 * the next step of the sequence wrote to the same dead address again,
 * and the big campaign would pick it up again too.
 *
 * The record is of the MAILBOX, not of the contact: the same address is
 * in two companies of the directory (the spreadsheet has the same person
 * twice), and a dead mailbox is dead for every contact that has it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('email_rebote')) {
            Schema::create('email_rebote', function (Blueprint $table) {
                $table->id();
                // The mailbox that does not exist.
                $table->string('email', 255)->unique();
                // The code of the answer of the server: "550-5.1.1" (the
                // account does not exist), "550 5.4.1" (the recipient
                // rejects it), "4xx" (temporal).
                $table->string('codigo', 40)->nullable();
                // What the server said, in its words.
                $table->string('motivo', 255)->nullable();
                // How many times it bounced: a mailbox that failed once
                // can fail many times (a temporary rejection is not a
                // dead mailbox).
                $table->unsignedInteger('veces')->default(1);
                // When it was marked as dead (the first time).
                $table->dateTime('marcado_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('email_rebote');
    }
};
