<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The fingerprint of the copy the seed last wrote.
 *
 * The copy of a step is DATA: it is edited by hand from the review screen
 * and approved there. The seed command (which writes the copy of the
 * repository into the database) must not overwrite a copy that a human
 * edited: it does not know the difference between "the file changed" and
 * "somebody rewrote this on purpose".
 *
 * So the seed leaves its fingerprint on every step it writes. The next
 * run compares the fingerprint of the file with the one in the database:
 *
 *   - Same fingerprint: the database still holds what the seed wrote, so
 *     the file can safely replace it (the file is the source of truth).
 *   - Different fingerprint: somebody edited the copy on screen. The
 *     seed leaves it alone and says so.
 *   - No fingerprint: an old row, written before this column existed.
 *     It is treated as "edited by hand" (the safe way).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('frio_paso', 'copy_hash')) {
            Schema::table('frio_paso', function (Blueprint $table) {
                $table->string('copy_hash', 64)->nullable()->after('etapa_destino');
            });
        }
    }

    public function down(): void
    {
        Schema::table('frio_paso', function (Blueprint $table) {
            $table->dropColumn('copy_hash');
        });
    }
};
