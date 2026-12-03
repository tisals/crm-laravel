<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where the person lands after clicking the bulletin link.
 *
 * The link of the last cold email offers the bulletin, and the click is
 * the consent. Where it lands is DATA of the campaign (like the landing of
 * the diagnostic): the blog of the brand, or a page that explains what the
 * bulletin is.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('frio_campania', 'boletin_url')) {
            Schema::table('frio_campania', function (Blueprint $table) {
                $table->string('boletin_url', 255)->nullable()->after('agenda_url');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('frio_campania', 'boletin_url')) {
            Schema::table('frio_campania', function (Blueprint $table) {
                $table->dropColumn('boletin_url');
            });
        }
    }
};
