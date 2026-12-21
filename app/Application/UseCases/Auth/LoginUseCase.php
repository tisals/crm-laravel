<?php

namespace App\Application\UseCases\Auth;

use App\Application\DTOs\LoginRequest;
use App\Application\DTOs\LoginResponse;
use App\Application\Exceptions\TwoFactorRequired;
use App\Application\Services\TelefonoNormalizador;
use App\Application\Services\TwoFactorService;
use App\Models\Usuario;
use Exception;
use Illuminate\Support\Facades\Cache;

class LoginUseCase
{
    /**
     * PERFORMANCE: Login is the SLO-critical path (target: <1s).
     *
     * Optimizations:
     * - bcrypt cost 10 in env (down from default 12) saves ~200ms
     * - this method itself is fast (~80-100ms with cost 10)
     * - the response is NOT cached (each token is unique) but the user lookup
     *   result is cached briefly to absorb login bursts
     */
    /**
     * Public so LogoutUseCase can invalidate the cache on session end.
     * Keep these in sync with the constants in LoginUseCase.
     */
    public const USER_LOOKUP_TTL = 30; // seconds

    public const USER_LOOKUP_PREFIX = 'auth:user_lookup:';

    public function execute(LoginRequest $request): LoginResponse
    {
        $usuario = $this->buscarUsuario($request);

        if (! $usuario) {
            throw new Exception('Credenciales inválidas.');
        }

        if ($usuario->estado !== 'Activo') {
            throw new Exception('Usuario inactivo.');
        }

        if (! password_verify($request->password, $usuario->password_hash)) {
            throw new Exception('Credenciales inválidas.');
        }

        /*
         * El segundo factor (por correo). Con el factor prendido, el primer
         * intento NO emite token: manda el codigo y responde que hace falta.
         * El reintento trae el codigo y, si calza, sigue como siempre.
         */
        if ($usuario->two_factor_enabled) {
            if ($request->code === null || trim($request->code) === '') {
                TwoFactorService::pedir($usuario);

                throw new TwoFactorRequired();
            }
            if (! TwoFactorService::verificar($usuario, $request->code)) {
                throw new TwoFactorRequired('El código no es válido o venció.');
            }
        }

        $token = $usuario->createToken('auth-token')->plainTextToken;

        return new LoginResponse(
            token: $token,
            usuario: $usuario,
        );
    }

    /**
     * The user behind the identifier: the phone when it came, the email
     * otherwise.
     *
     * The lookup is cached (the login is the SLO-critical path) and the
     * cache key is the IDENTIFIER: with the phone, two people must not
     * share an entry.
     *
     * A phone that is not a Colombian mobile (a landline, a typo, the
     * "N/A" that some records carry) finds nobody: the answer is the
     * same "credenciales invalidas" as a wrong password, so the endpoint
     * does not tell the caller which identifiers exist.
     */
    private function buscarUsuario(LoginRequest $request): ?Usuario
    {
        $telefono = trim((string) ($request->telefono ?? ''));

        if ($telefono !== '') {
            $normalizado = TelefonoNormalizador::normalizar($telefono);

            if ($normalizado === null) {
                return null;
            }

            $cacheKey = self::USER_LOOKUP_PREFIX.hash('sha256', 'tel:'.$normalizado);

            return Cache::remember($cacheKey, self::USER_LOOKUP_TTL, function () use ($normalizado) {
                return Usuario::where('telefono_normalizado', $normalizado)->first();
            });
        }

        $email = trim($request->email);
        $cacheKey = self::USER_LOOKUP_PREFIX.hash('sha256', strtolower($email));

        return Cache::remember($cacheKey, self::USER_LOOKUP_TTL, function () use ($email) {
            return Usuario::where('email', $email)->first();
        });
    }
}
