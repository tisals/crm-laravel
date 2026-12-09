<?php

namespace App\Empresas\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PR5 of `complementar-entidad` — request for the explicit enrichment
 * endpoint (`POST /api/v1/entidad/{id}/enriquecer`).
 *
 * Body (all optional):
 *   - `dominio`           — overrides the entity's own domain.
 *   - `razon_social_or_nit` — resolve the company by name/tax id instead of
 *                             by domain (the MCP's second-step query).
 *   - `sync`              — run the pipeline inline and return the result
 *                             instead of queueing the job.
 */
class EnriquecerEntidadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'dominio' => ['nullable', 'string', 'max:255'],
            'razon_social_or_nit' => ['nullable', 'string', 'max:255'],
            'sync' => ['nullable', 'boolean'],
        ];
    }
}
