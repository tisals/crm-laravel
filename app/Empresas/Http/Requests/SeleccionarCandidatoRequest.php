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
            // The candidate's data is only needed when the person PICKS a
            // candidate. With `dejar_como_esta` there is no candidate: the
            // company is resolved with the tax id it already carries.
            'candidato.dejar_como_esta' => ['nullable', 'boolean'],
            'candidato.razon_social' => ['required_without:candidato.dejar_como_esta', 'nullable', 'string', 'max:255'],
            'candidato.nit' => ['required_without:candidato.dejar_como_esta', 'nullable', 'string', 'max:64'],
        ];
    }

    /**
     * Whether the person decided to leave the company as it is.
     */
    public function dejarComoEsta(): bool
    {
        return (bool) $this->input('candidato.dejar_como_esta', false);
    }
}
