<?php

use App\Models\EntidadCanal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `complementar-entidad` — the contact channels of an entity.
 *
 * A company has several ways to be reached (a phone, a mobile, an email, its
 * website, its social networks, its address) and each one may come in
 * several flavours. `entidad` carries one value per kind; this table carries
 * the whole list, typed, so the front can show them without guessing.
 *
 * The migration seeds the table with what the CRM already had:
 *   - `entidad.direccion`      → a 'direccion' channel
 *   - `entidad.red_social_url` → a channel of the detected network
 *
 * The legacy columns stay: other modules read them, and removing them
 * would break them. This table is the complete view, not a replacement.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('entidad')) {
            return;
        }

        if (! Schema::hasTable('entidad_canal')) {
            Schema::create('entidad_canal', function (Blueprint $table) {
                $table->bigIncrements('id');

                $table->unsignedBigInteger('entidad_id');

                // telefono | movil | email | web | facebook | instagram |
                // linkedin | twitter | tiktok | youtube | whatsapp |
                // direccion | rut | otro
                $table->string('tipo', 32);

                $table->string('valor', 255);

                // A free label: "principal", "facturación", "sede Medellín"…
                $table->string('etiqueta', 100)->nullable();

                $table->boolean('es_principal')->default(false);

                // How the channel was obtained: 'crm', 'migracion', 'scraping'…
                $table->string('fuente', 32)->nullable();

                $table->string('estado', 50)->default('Activo');

                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();

                $table->timestamps();
                $table->softDeletes();

                $table->foreign('entidad_id', 'entidad_canal_entidad_id_foreign')
                    ->references('id')->on('entidad')
                    ->onDelete('cascade')->onUpdate('cascade');

                $table->index(['entidad_id', 'tipo'], 'entidad_canal_entidad_id_tipo_index');
            });
        }

        $this->seedFromEntidad();
    }

    public function down(): void
    {
        Schema::dropIfExists('entidad_canal');
    }

    /**
     * Copy the channels the CRM already had into the new table.
     */
    private function seedFromEntidad(): void
    {
        $now = now();

        DB::table('entidad')
            ->select('id', 'direccion')
            ->whereNotNull('direccion')
            ->where('direccion', '<>', '')
            ->orderBy('id')
            ->chunk(200, function ($entidades) use ($now): void {
                $rows = [];

                foreach ($entidades as $entidad) {
                    $rows[] = [
                        'entidad_id' => $entidad->id,
                        'tipo' => 'direccion',
                        'valor' => $entidad->direccion,
                        'es_principal' => 1,
                        'fuente' => 'migracion',
                        'estado' => 'Activo',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($rows !== []) {
                    DB::table('entidad_canal')->insert($rows);
                }
            });

        DB::table('entidad')
            ->select('id', 'red_social_url')
            ->whereNotNull('red_social_url')
            ->where('red_social_url', '<>', '')
            ->orderBy('id')
            ->chunk(200, function ($entidades) use ($now): void {
                $rows = [];

                foreach ($entidades as $entidad) {
                    $rows[] = [
                        'entidad_id' => $entidad->id,
                        'tipo' => EntidadCanal::tipoDesdeUrl((string) $entidad->red_social_url),
                        'valor' => $entidad->red_social_url,
                        'es_principal' => 1,
                        'fuente' => 'migracion',
                        'estado' => 'Activo',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($rows !== []) {
                    DB::table('entidad_canal')->insert($rows);
                }
            });
    }
};
