<?php

namespace App\Http\Requests;

use App\Application\Services\MultiAppRbacService;
use Illuminate\Foundation\Http\FormRequest;

class EntidadRequest extends FormRequest
{
    /**
     * The enrichment annex: the company's public data (the registry, the
     * Decreto 768/2022).
     *
     * The pipeline writes it, but whoever can ADMINISTER the enrichment
     * can CORRECT it: the registry does not publish the risk class of
     * every company, and a human knows better than a registry that
     * answered nothing.
     *
     * @var array<int, string>
     */
    private const CAMPOS_DE_ENRIQUECIMIENTO = [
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
    ];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('identificacion') && $this->input('identificacion') === '') {
            $this->merge(['identificacion' => null]);
        }
    }

    public function rules(): array
    {
        $entidadId = $this->route('id');

        $rules = [
            'tipo_persona' => 'required|in:Natural,Juridica',
            'tipo_id' => 'nullable|string|max:20',
            'identificacion' => 'nullable|string|max:50|unique:entidad,identificacion,'.$entidadId,
            'nombre' => 'required|string|max:255',
            'nombre_comercial' => 'nullable|string|max:255',
            'empresa_id' => 'nullable|integer|exists:entidad,id',
            'linea_negocio' => 'nullable|string|max:100',
            'direccion' => 'nullable|string|max:255',
            'ciudad_cod' => 'nullable|string|max:10|exists:ciudades,cod_municipio',
            'dominio' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'telefono' => 'nullable|string|max:50',
            'cantidad_empleados' => 'nullable|integer|min:0',
            'rut' => 'nullable|string|max:255',
            'logo' => 'nullable|string|max:255',
            'estado' => 'nullable|string|max:50',
        ];

        if ($this->puedeEditarEnriquecimiento()) {
            $rules += [
                'ciiu_codigo' => 'nullable|string|max:8',
                'ciiu_codigos' => 'nullable|array',
                'ciiu_codigos.*' => 'nullable|string|max:8',
                'clase_riesgo_ul_num' => 'nullable|integer|min:1|max:5',
                'clase_riesgo_ul_desc' => 'nullable|string|max:8',
                'sector_economico' => 'nullable|string|max:100',
                'camara_comercio' => 'nullable|string|max:100',
                'matricula' => 'nullable|string|max:50',
                'sigla' => 'nullable|string|max:50',
                'tipo_sociedad' => 'nullable|string|max:100',
                'organizacion_juridica' => 'nullable|string|max:100',
                'estado_registro' => 'nullable|string|max:64',
            ];
        }

        return $rules;
    }

    /**
     * Whether the user may correct the enrichment.
     *
     * It is the same permission as the one that lets him ask for the
     * enrichment of an entity: whoever can enrich can fix what the
     * enrichment left wrong.
     */
    public function puedeEditarEnriquecimiento(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        return app(MultiAppRbacService::class)
            ->hasPermission((int) $user->id, null, 'entidad.enriquecer');
    }

    /**
     * Sending the enrichment without permission is an ERROR, not a
     * silent no-op: the person would think it was saved.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            if ($this->puedeEditarEnriquecimiento()) {
                return;
            }

            foreach (self::CAMPOS_DE_ENRIQUECIMIENTO as $campo) {
                if ($this->has($campo)) {
                    $validator->errors()->add(
                        $campo,
                        'No tenés permiso para corregir los datos del enriquecimiento.'
                    );
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'tipo_persona.required' => 'El tipo de persona es obligatorio.',
            'tipo_persona.in' => 'El tipo de persona debe ser Natural o Juridica.',
            'identificacion.unique' => 'Esta identificación ya está registrada.',
            'nombre.required' => 'El nombre es obligatorio.',
            'ciudad_cod.exists' => 'La ciudad seleccionada no existe.',
        ];
    }
}
