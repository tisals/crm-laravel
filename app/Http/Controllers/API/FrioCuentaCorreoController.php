<?php

namespace App\Http\Controllers\API;

use App\Frio\Models\FrioCuentaCorreo;
use App\Http\Controllers\API\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
            'tope_diario' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'rotacion' => ['nullable', 'integer', 'min:0', 'max:20'],
            'usuario' => ['required', 'string', 'max:191'],
            'clave' => ['required', 'string', 'max:255'],
            'remitente_email' => ['required', 'email', 'max:191'],
            'remitente_nombre' => ['nullable', 'string', 'max:120'],
            'remitente_titulo' => ['nullable', 'string', 'max:120'],
            'activa' => ['nullable', 'boolean'],
        ]);

        $cuenta = FrioCuentaCorreo::create([
            'nombre' => $datos['nombre'],
            'host' => $datos['host'],
            'puerto' => $datos['puerto'] ?? 465,
            'tope_diario' => $datos['tope_diario'] ?? 900,
            'rotacion' => $datos['rotacion'] ?? 0,
            'usuario' => $datos['usuario'],
            'remitente_email' => $datos['remitente_email'],
            'remitente_nombre' => $datos['remitente_nombre'] ?? null,
            'remitente_titulo' => $datos['remitente_titulo'] ?? null,
            'activa' => $datos['activa'] ?? true,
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
            'rotacion' => ['nullable', 'integer', 'min:0', 'max:20'],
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
     * Checks that the account can authenticate: the password is decrypted
     * in memory, used, and never shown.
     */
    public function probar(FrioCuentaCorreo $cuenta): JsonResponse
    {
        $clave = $cuenta->clave();

        if ($clave === null) {
            return $this->errorResponse('La cuenta no tiene clave guardada.', 422);
        }

        try {
            // The class lives in Transport\Smtp since Symfony 6.1; the old
            // Transport\SmtpTransport path does not exist any more and the
            // test of the account failed with a "class not found" that had
            // nothing to do with the credentials.
            $transporte = new \Symfony\Component\Mailer\Transport\Smtp\SmtpTransport(
                $cuenta->host.':'.$cuenta->puerto,
                null,
                $cuenta->usuario,
                $clave
            );

            $transporte->start();

            return $this->successResponse([
                'host' => $cuenta->host,
                'puerto' => $cuenta->puerto,
                'usuario' => $cuenta->usuario,
                'remitente' => $cuenta->remitente_email,
            ], 200, 'Conexion correcta.');
        } catch (\Throwable $e) {
            return $this->errorResponse('No se pudo conectar: '.$e->getMessage(), 422);
        }
    }
}
