<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `campanas-contacto-frio` — the cold contact campaigns.
 *
 * Five tables, and nothing else: the entities, the contacts, the
 * opportunities, the pipelines and the follow-ups already exist and are
 * reused as they are.
 *
 *   - `frio_cuenta_correo` — the SMTP accounts. The password is encrypted
 *     with the APP_KEY and is never read back (it can only be rewritten).
 *   - `frio_campania` — a campaign: a brand, a sending account, a goal and
 *     its own pipeline.
 *   - `frio_paso` — a step of the sequence: a wait, a condition, the
 *     template and the CTA. The template is DATA, not code, so the strategy
 *     can be edited without a deploy.
 *   - `frio_suscriptor` — the state of one contact inside one campaign:
 *     which step it is in, when it can receive the next one and the legal
 *     basis it is being contacted under.
 *   - `frio_evento` — the event log (sent, opened, clicked, replied,
 *     unsubscribed). It is what makes the metrics possible without
 *     reconstructing history.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->createCuentasCorreo();
        $this->createCampanias();
        $this->createPasos();
        $this->createSuscriptores();
        $this->createEventos();
    }

    public function down(): void
    {
        Schema::dropIfExists('frio_evento');
        Schema::dropIfExists('frio_suscriptor');
        Schema::dropIfExists('frio_paso');
        Schema::dropIfExists('frio_campania');
        Schema::dropIfExists('frio_cuenta_correo');
    }

    private function createCuentasCorreo(): void
    {
        if (Schema::hasTable('frio_cuenta_correo')) {
            return;
        }

        Schema::create('frio_cuenta_correo', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->string('nombre', 120);
            $table->string('host', 120);
            $table->unsignedSmallInteger('puerto')->default(465);
            $table->string('usuario', 191);

            // The password, encrypted with the APP_KEY. It is write-only:
            // the screen that edits it never reads it back.
            $table->text('clave_cifrada')->nullable();

            $table->string('remitente_email', 191);
            $table->string('remitente_nombre', 120)->nullable();
            $table->string('remitente_titulo', 120)->nullable();

            $table->boolean('activa')->default(true);

            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();

            $table->timestamps();
            $table->softDeletes();
        });
    }

    private function createCampanias(): void
    {
        if (Schema::hasTable('frio_campania')) {
            return;
        }

        Schema::create('frio_campania', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->string('nombre', 120);
            $table->string('codigo', 32)->unique();

            // The brand: it is the domain the links are served from, so the
            // email shows the brand and not the CRM.
            $table->string('marca', 80)->nullable();
            $table->string('dominio', 120)->nullable();

            $table->unsignedBigInteger('cuenta_correo_id')->nullable();
            $table->unsignedBigInteger('pipeline_id')->nullable();

            $table->text('objetivo')->nullable();

            // The sending cap of the account (900/day for a Hostinger plan
            // that allows 1000).
            $table->unsignedInteger('tope_diario')->default(900);

            // Whether a natural person has to authorize before the commercial
            // sequence starts (the law does not treat every email the same).
            $table->boolean('requiere_autorizacion')->default(true);

            // The audience criteria, as data: {"cantidad_empleados_max": 100,
            // "area_tic": ["no", "desconocido"], "banda": ["critico"]}.
            $table->json('criterios')->nullable();

            // Where the CTA points (the digital diagnostic, the agenda).
            $table->string('diagnostico_url', 255)->nullable();
            $table->string('agenda_url', 255)->nullable();

            $table->boolean('activa')->default(false);

            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->foreign('cuenta_correo_id', 'frio_campania_cuenta_correo_id_foreign')
                ->references('id')->on('frio_cuenta_correo')
                ->onDelete('set null')->onUpdate('cascade');

            $table->index(['activa', 'codigo'], 'frio_campania_activa_codigo_index');
        });
    }

    private function createPasos(): void
    {
        if (Schema::hasTable('frio_paso')) {
            return;
        }

        Schema::create('frio_paso', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->unsignedBigInteger('campania_id');

            $table->unsignedInteger('orden');

            // 'autorizacion' (the informative first contact that asks for the
            // permission) or 'comercial'.
            $table->string('tipo', 20)->default('comercial');

            // The wait, in days, counted from the previous step. The
            // cadence of a campaign is explicit, step by step.
            $table->unsignedInteger('espera_dias')->default(0);

            // The condition that lets the step go out, as data:
            // {"autorizacion_estado": "autorizado"} or
            // {"banda": ["critico", "moderado"]}.
            $table->json('condicion')->nullable();

            $table->string('asunto', 255);
            $table->string('asunto_b', 255)->nullable();
            $table->string('asunto_c', 255)->nullable();
            $table->string('preheader', 255)->nullable();

            $table->longText('cuerpo');

            $table->string('cta_etiqueta', 120)->nullable();
            $table->string('cta_url', 255)->nullable();

            // The stage the contact lands on when the step goes out.
            $table->string('etapa_destino', 120)->nullable();

            // 'borrador' → 'aprobado' → the step can go out.
            $table->string('estado', 20)->default('borrador');
            $table->boolean('activo')->default(false);

            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->foreign('campania_id', 'frio_paso_campania_id_foreign')
                ->references('id')->on('frio_campania')
                ->onDelete('cascade')->onUpdate('cascade');

            $table->unique(['campania_id', 'orden'], 'frio_paso_campania_id_orden_unique');
        });
    }

    private function createSuscriptores(): void
    {
        if (Schema::hasTable('frio_suscriptor')) {
            return;
        }

        Schema::create('frio_suscriptor', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->unsignedBigInteger('campania_id');
            $table->unsignedBigInteger('entidad_id');
            $table->unsignedBigInteger('contacto_id');

            // 'institucional' (a mailbox that belongs to the company) or
            // 'persona_natural' (the data of a person).
            $table->string('tipo_destinatario', 32);

            // The legal basis: 'b2b_institucional',
            // 'persona_natural_registro_publico' or 'relacion_previa'.
            $table->string('base_legal', 48);

            // 'no_requerida' | 'pendiente' | 'autorizado' | 'rechazada' |
            // 'suprimido'.
            $table->string('autorizacion_estado', 20)->default('pendiente');

            // Why the contact was classified the way it was (auditable).
            $table->string('motivo_clasificacion', 255)->nullable();

            // 'critico' | 'moderado' | 'aceptable' — the SG-SST band.
            $table->string('banda', 20)->nullable();

            $table->unsignedBigInteger('paso_actual_id')->nullable();
            $table->unsignedBigInteger('proximo_paso_id')->nullable();
            $table->dateTime('proximo_envio_at')->nullable();

            $table->dateTime('primer_envio_at')->nullable();
            $table->dateTime('ultimo_envio_at')->nullable();
            $table->unsignedInteger('envios_total')->default(0);

            // 'activo' | 'pausado' | 'completado' | 'suprimido'.
            $table->string('estado', 20)->default('activo');

            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->foreign('campania_id', 'frio_suscriptor_campania_id_foreign')
                ->references('id')->on('frio_campania')
                ->onDelete('cascade')->onUpdate('cascade');

            $table->foreign('entidad_id', 'frio_suscriptor_entidad_id_foreign')
                ->references('id')->on('entidad')
                ->onDelete('cascade')->onUpdate('cascade');

            $table->foreign('contacto_id', 'frio_suscriptor_contacto_id_foreign')
                ->references('id')->on('contacto')
                ->onDelete('cascade')->onUpdate('cascade');

            $table->unique(['campania_id', 'contacto_id'], 'frio_suscriptor_campania_id_contacto_id_unique');

            // The scheduler reads the eligible ones by these columns.
            $table->index(['campania_id', 'estado', 'proximo_envio_at'], 'frio_suscriptor_campania_id_estado_proximo_envio_at_index');
        });
    }

    private function createEventos(): void
    {
        if (Schema::hasTable('frio_evento')) {
            return;
        }

        Schema::create('frio_evento', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->unsignedBigInteger('campania_id');
            $table->unsignedBigInteger('suscriptor_id')->nullable();
            $table->unsignedBigInteger('entidad_id')->nullable();
            $table->unsignedBigInteger('paso_id')->nullable();

            // 'correo_enviado' | 'apertura' | 'clic' | 'respuesta' |
            // 'baja' | 'agenda' | 'diagnostico' | 'rebote'.
            $table->string('evento', 40);

            $table->dateTime('ts')->useCurrent();

            $table->json('meta')->nullable();

            $table->timestamps();

            $table->foreign('campania_id', 'frio_evento_campania_id_foreign')
                ->references('id')->on('frio_campania')
                ->onDelete('cascade')->onUpdate('cascade');

            $table->index(['campania_id', 'evento', 'ts'], 'frio_evento_campania_id_evento_ts_index');
            $table->index(['entidad_id', 'ts'], 'frio_evento_entidad_id_ts_index');
        });
    }
};
