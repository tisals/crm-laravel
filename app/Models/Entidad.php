<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\CRM\Models\Oportunidad;

class Entidad extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'entidad';

    /**
     * The enrichment lifecycle, as the column default.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'enrichment_status' => 'pending',
    ];

    protected $fillable = [
        'tipo_persona',
        'tipo_id',
        'identificacion',
        'nombre',
        'nombre_comercial',
        'empresa_id',
        'linea_negocio',
        'direccion',
        'ciudad_cod',
        'dominio',
        'email',
        'telefono',
        'cantidad_empleados',
        'area_tic',
        'rut',
        'logo',
        'estado',
        'allowed_domains',
        'webhook_url',
        'webhook_secret',
        'webhook_enabled',
        // The enrichment annex (the company's public data). It is written
        // by the pipeline, but whoever can ADMINISTER the enrichment can
        // CORRECT it (the registry does not publish the risk class of
        // every company, for example).
        'ciiu_codigo',
        'ciiu_codigos',
        'clase_riesgo_ul_num',
        'clase_riesgo_ul_desc',
        'sector_economico',
        'camara_comercio',
        'matricula',
        'sigla',
        'tipo_sociedad',
        'organizacion_juridica',
        'estado_registro',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'webhook_enabled' => 'boolean',
        // Enrichment (PR1 of `complementar-entidad`).
        'ciiu_codigos' => 'array',
        'candidatos_json' => 'array',
        'clase_riesgo_ul_num' => 'integer',
        'enriquecido_at' => 'datetime',
        // La revision humana de un NIT repetido (ver `MergeEntidadesService`).
        'nit_verificado_at' => 'datetime',
    ];

    /**
     * Validar si un dominio está permitido para esta entidad.
     */
    public function isDomainAllowed(string $domain): bool
    {
        if (empty($this->allowed_domains)) {
            return false; // Si no hay dominios configurados, denegar todo
        }

        $allowedDomains = array_map(
            fn ($d) => trim(strtolower($d)),
            explode(',', $this->allowed_domains)
        );

        $domain = strtolower(trim($domain));

        // Verificar dominio exacto o subdominios
        foreach ($allowedDomains as $allowed) {
            if ($domain === $allowed) {
                return true;
            }
            // Permitir subdominios (ej: api.sailus.com matches sailus.com)
            if (str_ends_with($domain, '.'.$allowed)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verificar si webhooks están habilitados para esta entidad.
     */
    public function hasWebhooksEnabled(): bool
    {
        return $this->webhook_enabled && ! empty($this->webhook_url);
    }

    /**
     * Obtener configuración de webhook.
     */
    public function getWebhookConfig(): ?array
    {
        if (! $this->hasWebhooksEnabled()) {
            return null;
        }

        return [
            'url' => $this->webhook_url,
            'secret' => $this->webhook_secret,
        ];
    }

    public function usuarios(): BelongsToMany
    {
        return $this->belongsToMany(Usuario::class, 'entidad_usuario', 'entidad_id', 'usuario_id')
            ->withTimestamps();
    }

    public function contactos()
    {
        return $this->hasMany(Contacto::class, 'entidad_id');
    }

    /**
     * The contact channels of the entity (phone, email, web, social
     * networks, address) — the full list, typed.
     */
    public function canales(): HasMany
    {
        return $this->hasMany(EntidadCanal::class, 'entidad_id');
    }

    public function oportunidades()
    {
        return $this->hasMany(Oportunidad::class, 'entidad_id');
    }

    public function ciudad()
    {
        return $this->belongsTo(Ciudad::class, 'ciudad_cod', 'cod_municipio');
    }

    // ── PR1 of `complementar-entidad` ───────────────────────────────────

    /**
     * The enrichment lives in the entity's own columns: the tax id of the
     * registry (`nit`), the economic activities (`ciiu_codigo`,
     * `ciiu_codigos`), the Decreto 768/2022 risk class
     * (`clase_riesgo_ul_num` / `_desc`), the economic sector
     * (`sector_economico`) and the lifecycle (`enrichment_status`).
     *
     * `enrichment_status`:
     *
     *   - 'pending'         — nothing resolved yet (the column default)
     *   - 'enriched'        — the pipeline resolved the company
     *   - 'needs_selection' — homonymia, awaiting the user's pick
     *   - 'failed'          — the pipeline exhausted its retries
     *   - 'skipped'         — Habeas Data exclude mode returned null
     */
}
