<?php

namespace App\Empresas\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Request for the BULK enrichment trigger of the directory module
 * (`POST /api/v1/entidad/enriquecer`).
 *
 * The front's directory lists many companies; from there the user can fire
 * the enrichment for one or many of them — the ones selected, or every
 * entity sitting in a given state (the pending homonymies, for instance).
 *
 * Body:
 *   - `entidad_ids`  — the entities to enrich. Optional when `estado` is
 *                       given (then the filter picks them).
 *   - `estado`       — 'pending' | 'enriched' | 'needs_selection' |
 *                       'failed' | 'skipped'. Optional.
 *   - `forzar`       — re-enrich even the ones that already have data
 *                       (bypasses the cache).
 *   - `limite`       — how many entities at most (default 100, max 500).
 */
class EnriquecerEntidadesRequest extends FormRequest
{
    /**
     * The enrichment states an entity can sit in.
     */
    public const ESTADOS = ['pending', 'enriched', 'needs_selection', 'failed', 'skipped'];

    /**
     * The ceiling of one bulk call: the queue would be flooded otherwise.
     */
    public const LIMITE_MAXIMO = 500;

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
            'entidad_ids' => ['nullable', 'array', 'max:'.self::LIMITE_MAXIMO],
            'entidad_ids.*' => ['integer', 'min:1'],
            'estado' => ['nullable', 'string', 'in:'.implode(',', self::ESTADOS)],
            'forzar' => ['nullable', 'boolean'],
            'limite' => ['nullable', 'integer', 'min:1', 'max:'.self::LIMITE_MAXIMO],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'entidad_ids.max' => 'No se pueden enrichcer más de '.self::LIMITE_MAXIMO.' entidades por llamada.',
            'estado.in' => 'El estado debe ser uno de: '.implode(', ', self::ESTADOS).'.',
            'limite.max' => 'El límite máximo es '.self::LIMITE_MAXIMO.'.',
        ];
    }

    /**
     * Whether the call asks for a re-enrichment.
     */
    public function forzar(): bool
    {
        return $this->boolean('forzar');
    }

    /**
     * How many entities at most.
     */
    public function limite(): int
    {
        $limite = (int) $this->input('limite', 100);

        return max(1, min($limite, self::LIMITE_MAXIMO));
    }
}
