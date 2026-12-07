<?php

namespace App\Http\Controllers\API;

use App\Frio\Models\FrioCuentaCorreo;
use App\Http\Controllers\API\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Mail\ComunicadoFrioMail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

/**
 * The sending accounts (SMTP).
 *
 * The password is encrypted with the APP_KEY and is WRITE-ONLY: it is
 * never returned by the API, it can only be rewritten. That is why it is
 * not in the `.env` and not in the code: it is data, in the database, and
 * it is edited from a screen.
 */
class FrioCuentaCorreoController extends Controller
{
    use ApiResponse;

    public function index(): JsonResponse
    {
        $cuentas = FrioCuentaCorreo::query()
            ->withCount('campanias')
            ->orderBy('nombre')
            ->get();

        return $this->successResponse($cuentas);
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'max:120'],
            'host' => ['required', 'string', 'max:120'],
            'puerto' => ['nullable', 'integer', 'min:1', 'max:65535'],
            // The default is the limit of the PROVIDER (Hostinger: 100
            // emails per DAY per mailbox), not the old 900: an account
            // created with the wrong cap spends the whole budget of the
            // day in the first minutes and the provider answers 451.
            'tope_diario' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'envios_por_hora' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'rotacion' => ['nullable', 'integer', 'min:0', 'max:20'],
            'usuario' => ['required', 'string', 'max:191'],
            'clave' => ['required', 'string', 'max:255'],
            'remitente_email' => ['required', 'email', 'max:191'],
            'remitente_nombre' => ['nullable', 'string', 'max:120'],
            'remitente_titulo' => ['nullable', 'string', 'max:120'],
            'activa' => ['nullable', 'boolean'],
            'jornada_inicio' => ['nullable', 'integer', 'min:0', 'max:23'],
            'jornada_inicio_min' => ['nullable', 'integer', 'min:0', 'max:59'],
            'jornada_fin' => ['nullable', 'integer', 'min:0', 'max:23'],
            'jornada_fin_min' => ['nullable', 'integer', 'min:0', 'max:59'],
        ]);

        $cuenta = FrioCuentaCorreo::create([
            'nombre' => $datos['nombre'],
            'host' => $datos['host'],
            'puerto' => $datos['puerto'] ?? 465,
            'tope_diario' => $datos['tope_diario'] ?? 100,
            // 12 por hora: 12 x 8,5 horas de ventana = 102, lo que cabe
            // JUSTO en el limite diario del proveedor sin gastarlo de golpe.
            'envios_por_hora' => $datos['envios_por_hora'] ?? 12,
            'rotacion' => $datos['rotacion'] ?? 0,
            'usuario' => $datos['usuario'],
            'remitente_email' => $datos['remitente_email'],
            'remitente_nombre' => $datos['remitente_nombre'] ?? null,
            'remitente_titulo' => $datos['remitente_titulo'] ?? null,
            'activa' => $datos['activa'] ?? true,
            'jornada_inicio' => $datos['jornada_inicio'] ?? 7,
            'jornada_inicio_min' => $datos['jornada_inicio_min'] ?? 30,
            'jornada_fin' => $datos['jornada_fin'] ?? 16,
            'jornada_fin_min' => $datos['jornada_fin_min'] ?? 0,
        ]);

        // Through the mutator: the password is encrypted, never stored raw.
        $cuenta->clave = $datos['clave'];
        $cuenta->save();

        return $this->successResponse($cuenta->fresh(), 201, 'Cuenta creada.');
    }

    public function update(Request $request, FrioCuentaCorreo $cuenta): JsonResponse
    {
        $datos = $request->validate([
            'nombre' => ['sometimes', 'string', 'max:120'],
            'host' => ['sometimes', 'string', 'max:120'],
            'puerto' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'tope_diario' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'envios_por_hora' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'rotacion' => ['nullable', 'integer', 'min:0', 'max:20'],
            'jornada_inicio' => ['nullable', 'integer', 'min:0', 'max:23'],
            'jornada_inicio_min' => ['nullable', 'integer', 'min:0', 'max:59'],
            'jornada_fin' => ['nullable', 'integer', 'min:0', 'max:23'],
            'jornada_fin_min' => ['nullable', 'integer', 'min:0', 'max:59'],
            'usuario' => ['sometimes', 'string', 'max:191'],
            // The password is optional: if it is not sent, the current one
            // stays. It is never read back.
            'clave' => ['nullable', 'string', 'max:255'],
            'remitente_email' => ['sometimes', 'email', 'max:191'],
            'remitente_nombre' => ['nullable', 'string', 'max:120'],
            'remitente_titulo' => ['nullable', 'string', 'max:120'],
            'activa' => ['nullable', 'boolean'],
        ]);

        $clave = $datos['clave'] ?? null;
        unset($datos['clave']);

        $cuenta->update($datos);

        if (filled($clave)) {
            $cuenta->clave = $clave;
            $cuenta->save();
        }

        return $this->successResponse($cuenta->fresh(), 200, 'Cuenta actualizada.');
    }

    /**
     * Checks that the account can send: the password is decrypted in
     * memory, a test email goes to the account itself, and nothing is
     * shown.
     *
     * The test goes through the SAME transport the engine uses (the
     * mailer of Laravel with the account's own settings). A test that
     * went through a different one would prove nothing about the
     * sending, and it would miss the two things that fail in the field:
     * a wrong scheme for the port and a "from" that the provider does
     * not accept.
     */
    public function probar(FrioCuentaCorreo $cuenta): JsonResponse
    {
        $clave = $cuenta->clave();

        if ($clave === null) {
            return $this->errorResponse('La cuenta no tiene clave guardada, o la clave no se puede leer.', 422);
        }

        try {
            config(['mail.mailers.frio' => [
                'transport' => 'smtp',
                'host' => $cuenta->host,
                'port' => (int) $cuenta->puerto,
                'encryption' => (int) $cuenta->puerto === 465 ? 'ssl' : 'tls',
                'username' => $cuenta->usuario,
                'password' => $clave,
                'timeout' => 30,
            ]]);

            Mail::mailer('frio')->send(new ComunicadoFrioMail(
                'Prueba de envío — '.now()->format('d/m/Y H:i'),
                'Este es un correo de prueba de la cuenta "'.$cuenta->nombre.'".'
                ."\n\n"
                .'Si lo estás leyendo, la cuenta puede enviar. No hay nada que responder.',
                $cuenta->remitente_email,
                $cuenta->remitente_email,
                $cuenta->remitente_nombre ?: 'Minerva',
            ));

            return $this->successResponse([
                'host' => $cuenta->host,
                'puerto' => $cuenta->puerto,
                'usuario' => $cuenta->usuario,
                'remitente' => $cuenta->remitente_email,
            ], 200, 'Conexión correcta: se envió un correo de prueba a '.$cuenta->remitente_email.'.');
        } catch (\Throwable $e) {
            return $this->errorResponse('No se pudo enviar: '.$e->getMessage(), 422);
        }
    }
}
