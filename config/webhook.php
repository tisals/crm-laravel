<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Outbound Webhook Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for sending webhook events to external services (FastAPI).
    |
    */

    'outbound' => [

        /*
        |--------------------------------------------------------------------------
        | Webhook URL
        |--------------------------------------------------------------------------
        |
        | The URL to send outbound webhook requests to.
        |
        */

        'url' => env('WEBHOOK_OUTBOUND_URL', 'http://localhost:8000/api/webhook/crm'),

        /*
        |--------------------------------------------------------------------------
        | HMAC Secret
        |--------------------------------------------------------------------------
        |
        | The secret key used to sign outbound webhook payloads with HMAC-SHA256.
        |
        */

        'secret' => env('WEBHOOK_OUTBOUND_SECRET', 'your-webhook-secret-key'),

    ],

    /*
    |--------------------------------------------------------------------------
    | N8N Pipeline Webhook Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for sending pipeline etapa change events to n8n.
    |
    */

    'n8n_pipeline' => [

        'url' => env('N8N_PIPELINE_WEBHOOK_URL', 'https://prod-sailus-getway.jsvdny.easypanel.host/api/v1/webhook/crm-outbound'),

        'secret' => env('N8N_PIPELINE_WEBHOOK_SECRET'),

    ],

    /*
    |--------------------------------------------------------------------------
    | Mercurio CQRS mirror — Contract A (personas.snapshot.sync)
    |--------------------------------------------------------------------------
    |
    | Push channel for the `mercurio_personas_snapshot` read model. The
    | receiver expects a FLAT top-level body (event / action / persona_id /
    | entidad_id / occurred_at / event_id / snapshot) — see
    | `Docs/integrations/mercurio-webhook-contracts.md`.
    |
    | `EMIT_PERSONA_SNAPSHOT_WEBHOOK=false` is the emergency kill-switch: the
    | emitter logs a structured skip and pushes nothing.
    |
    */

    'personas_snapshot' => [

        'enabled' => filter_var(env('EMIT_PERSONA_SNAPSHOT_WEBHOOK', true), FILTER_VALIDATE_BOOLEAN),

        'url' => env('PERSONA_SNAPSHOT_WEBHOOK_URL', 'http://mercurio-fastapi-dev:8000/api/v1/webhook/personas-snapshot'),

        'secret' => env('PERSONA_SNAPSHOT_WEBHOOK_SECRET') ?: env('WEBHOOK_OUTBOUND_SECRET', 'your-webhook-secret-key'),

    ],

    /*
    |--------------------------------------------------------------------------
    | Mercurio CQRS mirror — Contract B (entidades.snapshot.sync)
    |--------------------------------------------------------------------------
    |
    | Push channel for the `mercurio_entidades_snapshot` read model. Same
    | flat-body contract as Contract A; the dedup key is the UUIDv4
    | `event_id` carried at the top level of the body.
    |
    | `EMIT_ENTIDADES_SNAPSHOT_WEBHOOK=false` is the emergency kill-switch.
    |
    */

    'entidades_snapshot' => [

        'enabled' => filter_var(env('EMIT_ENTIDADES_SNAPSHOT_WEBHOOK', true), FILTER_VALIDATE_BOOLEAN),

        'url' => env('ENTIDADES_SNAPSHOT_WEBHOOK_URL', 'http://mercurio-fastapi-dev:8000/api/v1/webhook/entidades-snapshot'),

        'secret' => env('ENTIDADES_SNAPSHOT_WEBHOOK_SECRET') ?: env('WEBHOOK_OUTBOUND_SECRET', 'your-webhook-secret-key'),

    ],

];
