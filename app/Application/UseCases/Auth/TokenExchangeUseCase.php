<?php

namespace App\Application\UseCases\Auth;

use App\Application\Services\AuthAuditService;
use App\Application\Services\IdentidadTenantService;
use App\Models\Usuario;
use Illuminate\Support\Facades\Hash;

/**
 * TokenExchangeUseCase — the login of Mercury (the SSO broker).
 *
 * Mercury forwards the credentials here and reads three things from the
 * answer:
 *
 *   - `apps`: the apps the user has access to, with their permissions.
 *   - `tenants` (it renames `entidades`): the tenants the user belongs
 *     to, each with ITS apps (the slugs). Its JWT carries the `tenants`
 *     claim and the membership check of an app reads
 *     `app_slug in tenants[].apps`: a tenant without its apps fails the
 *     check and the app does not launch.
 *   - `user`/`usuario`: who is logging in.
 *
 * The answer is the SCOPE of the user, not the whole directory: the
 * tenants he works (one, or the ones the data says), and the apps of
 * those tenants. It used to answer `apps: []` and `entidades: []`, which
 * left Mercury without a tenant and without apps.
 */
class TokenExchangeUseCase
{
    public function __construct(
        private AuthAuditService $audit,
        private IdentidadTenantService $identidad,
    ) {}

    /**
     * @param  string|null  $password  null cuando la identidad viene AFIRMADA por
     *                                un servicio de confianza (Mercury), que ya
     *                                valido el JWT del usuario: en ese camino no
     *                                hay password que comparar.
     * @return array{token: string, access_token: string, usuario: array, user: array, apps: array, entidades: array, tenants: array, expires_at: string}|null
     */
    public function execute(string $email, ?string $password, string $ip, ?string $userAgent, ?string $requestId, bool $serviceAsserted = false): ?array
    {
        $user = Usuario::where('email', $email)->first();

        if (! $user) {
            $this->audit->log('token_exchange.failed', null, $ip, $userAgent, $requestId, [
                'reason' => 'user_not_found',
                'email_domain' => substr($email, strpos($email, '@') ?: 0),
            ]);

            return null;
        }

        if (! $serviceAsserted && ! Hash::check((string) $password, $user->password_hash)) {
            $this->audit->log('token_exchange.failed', (int) $user->id, $ip, $userAgent, $requestId, [
                'reason' => 'invalid_credentials',
            ]);

            return null;
        }

        // Block inactive users (mirror LoginUseCase behaviour)
        if ($user->estado !== 'Activo') {
            $this->audit->log('token_exchange.failed', (int) $user->id, $ip, $userAgent, $requestId, [
                'reason' => 'inactive_user',
            ]);

            return null;
        }

        // Create Sanctum token with TTL configurable via env
        $ttl = (int) env('TOKEN_EXCHANGE_TTL', 3600);
        $expiresAt = now()->addSeconds($ttl);
        $token = $user->createToken('token-exchange', ['*'], $expiresAt)->plainTextToken;

        $usuarioShape = [
            'id' => (int) $user->id,
            'email' => $user->email,
            'nombres' => $user->nombre,
        ];

        // The apps the user reaches, and the tenants he works with (each
        // one with its apps): the scope of the user, in the shape the
        // SSO broker reads.
        $apps = $this->identidad->appsDe((int) $user->id, (int) $user->rol_id);
        $tenants = $this->identidad->tenantsDe((int) $user->id, (int) $user->rol_id);

        $this->audit->log('token_exchange.success', (int) $user->id, $ip, $userAgent, $requestId, [
            'app_count' => count($apps),
            'entidades_count' => count($tenants),
            'ttl' => $ttl,
        ]);

        return [
            // Project convention (Spanish)
            'token' => $token,
            'usuario' => $usuarioShape,
            'apps' => $apps,
            'entidades' => $tenants,
            // The vocabulary of the SSO broker (it renames `entidades` to
            // `tenants` when the answer does not have it).
            'tenants' => $tenants,
            // OAuth-style aliases for external consumers (Mercurio v1)
            'access_token' => $token,
            'user' => $usuarioShape,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }
}
