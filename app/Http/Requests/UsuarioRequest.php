<?php

namespace App\Http\Requests;

use App\Application\Services\TelefonoNormalizador;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

class UsuarioRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $userId = $this->route('id');

        return [
            'nombre' => 'required|string|max:150',
            'email' => 'required|email|max:150|unique:usuarios,email'.($userId ? ",{$userId}" : ''),
            // El telefono con el que la persona puede entrar. Es opcional:
            // el correo sigue siendo identificador.
            'telefono' => [
                'nullable',
                'string',
                'max:30',
                function (string $attribute, mixed $value, \Closure $fail) use ($userId): void {
                    if (trim((string) $value) === '') {
                        return;
                    }

                    $normalizado = TelefonoNormalizador::normalizar((string) $value);

                    if ($normalizado === null) {
                        $fail('El teléfono debe ser un móvil colombiano: 10 dígitos, con o sin el +57.');

                        return;
                    }

                    // El telefono es un identificador de entrada: dos cuentas
                    // con el mismo telefono harian la entrada ambigua.
                    $otro = DB::table('usuarios')
                        ->where('telefono_normalizado', $normalizado)
                        ->when($userId, fn ($q) => $q->where('id', '!=', $userId))
                        ->exists();

                    if ($otro) {
                        $fail('Ese teléfono ya está en uso por otra cuenta.');
                    }
                },
            ],
            'password' => $this->isMethod('POST') ? 'required|string|min:8' : 'nullable|string|min:8',
            'rol_id' => 'required|exists:roles,id',
            'estado' => 'nullable|string|max:20',
            // The entities the user is assigned to. The link is what gives
            // it the apps of its brand (Vesta), so the form of the user
            // sends them WITH the user instead of a second round trip that
            // could fail half way.
            'entidad_ids' => 'nullable|array',
            'entidad_ids.*' => 'integer|exists:entidad,id',
            // The role the user holds IN each app (the N:M). A user has
            // ONE global role and, in each app he reaches, the role he
            // holds there: Patricia Moreno is a Comercial in the CRM and
            // the administrator of Vesta.
            'roles_por_app' => 'nullable|array',
            'roles_por_app.*.app_id' => 'required|integer|exists:apps,id',
            'roles_por_app.*.rol_id' => 'nullable|integer|exists:roles,id',
        ];
    }

    public function messages(): array
    {
        return [
            'nombre.required' => 'El nombre es obligatorio.',
            'email.required' => 'El email es obligatorio.',
            'email.email' => 'El email debe ser válido.',
            'email.unique' => 'El email ya está registrado.',
            'password.required' => 'La contraseña es obligatoria.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            'rol_id.required' => 'El rol es obligatorio.',
            'rol_id.exists' => 'El rol seleccionado no existe.',
        ];
    }
}
