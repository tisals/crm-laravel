<?php

namespace App\Empresas\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PR5 of `complementar-entidad` — request for the homonymia selection
 * endpoint (`POST /api/v1/entidad/{id}/enriquecer/seleccionar`).
 *
 * Body: `{"candidato": {"razon_social": "...", "nit": "..."}}`
 */
class SeleccionarCandidatoRequest extends FormRequest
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
            'candidato' => ['required', 'array'],
            'candidato.razon_social' => ['required', 'string', 'max:255'],
            'candidato.nit' => ['required', 'string', 'max:64'],
        ];
    }
}
