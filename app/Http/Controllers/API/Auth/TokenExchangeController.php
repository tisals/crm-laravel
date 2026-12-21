<?php

namespace App\Http\Controllers\API\Auth;

use App\Application\Exceptions\TwoFactorRequired;
use App\Application\UseCases\Auth\TokenExchangeUseCase;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TokenExchangeController extends Controller
{
    public function __construct(
        private TokenExchangeUseCase $useCase,
    ) {}

    /**
     * Canje de token por ASERCION DE SERVICIO.
     *
     * Mercury (el broker) ya valido el JWT del usuario y necesita un token
     * Sanctum DE ESE usuario. El broker nunca tuvo la password (la tiene el
     * navegador), asi que no puede hacer el canje normal: antes mandaba una
     * "one time password" inventada y el CRM respondia 401.
     *
     * Con `X-Mercurio-Key` (el secreto compartido, `MERCURIO_API_KEY`) el
     * CRM acepta la identidad afirmada y emite el token. Es un secreto entre
     * dos servidores: a diferencia de una API key de entidad (cuyo dominio es
     * semi-publico), NO habilita a un tercero a afirmar identidades.
     */
    private function esServicioDeConfianza(Request $request): bool
    {
        $configurado = (string) config('services.mercurio.api_key', '');
        $recibido = (string) $request->header('X-Mercurio-Key', '');

        return $configurado !== '' && $recibido !== '' && hash_equals($configurado, $recibido);
    }

    public function __invoke(Request $request): JsonResponse
    {
        $esServicio = $this->esServicioDeConfianza($request);

        $validated = $request->validate([
            // El identificador es el correo O el telefono: la persona
            // entra con el que recuerda.
            'email' => 'nullable|email',
            'telefono' => 'nullable|string|max:30',
            'password' => $esServicio ? 'nullable|string' : 'required|string|min:1',
            // El codigo del segundo factor: solo viaja en el reintento.
            'code' => 'nullable|string|max:16',
        ], [
            'email.email' => 'El email debe ser válido.',
            'password.required' => 'La contraseña es obligatoria.',
        ]);

        if (empty($validated['email']) && empty($validated['telefono'])) {
            return response()->json([
                'success' => false,
                'error' => 'invalid_request',
                'message' => 'Se requiere el correo o el teléfono.',
            ], 422);
        }

        $ip = $request->header('X-Forwarded-For')
            ? explode(',', $request->header('X-Forwarded-For'))[0]
            : $request->ip();
        $userAgent = $request->userAgent();
        $requestId = $request->header('X-Request-ID');

        try {
            $result = $this->useCase->execute(
                (string) ($validated['email'] ?? ''),
                $esServicio ? null : $validated['password'],
                $ip,
                $userAgent,
                $requestId,
                serviceAsserted: $esServicio,
                code: $validated['code'] ?? null,
                telefono: $validated['telefono'] ?? null,
            );
        } catch (TwoFactorRequired $e) {
            // No es "credenciales invalidas": el cliente tiene que pedir el
            // codigo y reintentar con el.
            $limite = $e->codigo === 'two_factor_rate_limited';

            return response()->json([
                'success' => false,
                'error' => $e->codigo,
                'message' => $e->getMessage(),
            ], $limite ? 429 : 401);
        }

        if ($result === null) {
            return response()->json([
                'success' => false,
                'error' => 'invalid_credentials',
            ], 401);
        }

        return response()->json([
            'success' => true,
            'data' => $result,
        ], 200);
    }
}