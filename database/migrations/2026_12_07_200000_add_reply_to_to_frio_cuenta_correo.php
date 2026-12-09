<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The mailbox that receives the replies.
     *
     * The strategy of the campaigns is: `contacto@` is read by a person and
     * the mailboxes `contacto1..9` send on their own. But the provider only
     * lets a mailbox send as its OWN address (or as an alias configured in
     * its panel): asking it to send as `contacto@` is refused with
     * "553 Sender address rejected: not owned by user".
     *
     * The `Reply-To` header is the way out that needs no work in the
     * provider's panel: the message leaves as `contacto1@` (which the
     * provider accepts) and the answer goes to `contacto@` (which a person
     * reads). The header is not validated by the provider, unlike the
     * sender.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('frio_cuenta_correo', 'reply_to')) {
            Schema::table('frio_cuenta_correo', function (Blueprint $table) {
                $table->string('reply_to')->nullable()->after('remitente_titulo');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('frio_cuenta_correo', 'reply_to')) {
            Schema::table('frio_cuenta_correo', function (Blueprint $table) {
                $table->dropColumn('reply_to');
            });
        }
    }
};
