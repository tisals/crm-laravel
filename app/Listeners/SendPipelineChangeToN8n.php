<?php

namespace App\Listeners;

use App\Events\PipelineEtapaChanged;
use App\Infrastructure\Webhook\CrmWebhookSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\CRM\Models\Oportunidad;
use Modules\CRM\Models\Pipeline;

class SendPipelineChangeToN8n implements ShouldQueue
{
    public function __construct(
        private CrmWebhookSender $sender
    ) {}

    public function handle(PipelineEtapaChanged $event): void
    {
        if (! config('webhook.n8n_pipeline.url')) {
            return;
        }

        // Eager load relationships for enriched payload. The model is
        // resolved THROUGH THE CONTAINER (not with a static call): the
        // static call bypasses the container and the model of the test
        // (and any other binding) is never used.
        $oportunidad = app(Oportunidad::class)
            ->with(['contacto', 'entidad.usuarios', 'pipelineEtapa'])
            ->find($event->oportunidadId);

        // Comercial asignado comes from entidad_usuario pivot
        $comercial = $oportunidad?->entidad?->usuarios?->first();

        // The pipeline, read BY ITS KEY when the attribute is not the
        // model: the `oportunidad` table has a legacy column named
        // `pipeline` (the name of the pipeline, from the old CSV import)
        // and that column SHADOWS the relation, so
        // `$oportunidad->pipeline` returns a STRING and reading
        // `->nombre` on it kills the job. Every stage change of a
        // campaign died here.
        $pipeline = $oportunidad?->pipeline;

        if (! $pipeline instanceof Pipeline) {
            $pipeline = $oportunidad?->pipeline_id !== null
                ? Pipeline::find($oportunidad->pipeline_id)
                : null;
        }

        $payload = [
            'dedup_key' => 'pipeline-change-'.$event->oportunidadId.'-'.$event->timestamp,
            'oportunidad_id' => $event->oportunidadId,
            'oportunidad_codigo' => $oportunidad?->codigo,
            'previous_etapa_id' => $event->previousEtapaId,
            'new_etapa_id' => $event->newEtapaId,
            'pipeline_id' => $event->pipelineId,
            'pipeline_nombre' => $pipeline?->nombre,
            'pipeline_codigo' => $pipeline?->codigo,
            'etapa_nombre' => $oportunidad?->pipelineEtapa?->nombre,
            'contacto_nombre' => $oportunidad?->contacto
                ? trim($oportunidad->contacto->nombres.' '.$oportunidad->contacto->apellidos)
                : null,
            'contacto_email' => $oportunidad?->contacto?->email_contacto,
            'entidad_nombre' => $oportunidad?->entidad?->nombre,
            'asesor_nombre' => $comercial?->nombre,
            'asesor_email' => $comercial?->email,
            'asesor_telefono' => $comercial?->telefono,
            'timestamp' => $event->timestamp,
            'user_id' => $event->userId,
        ];

        $this->sender->send(
            event: 'pipeline.etapa_changed',
            data: $payload,
            configPrefix: 'n8n_pipeline',
        );
    }
}
