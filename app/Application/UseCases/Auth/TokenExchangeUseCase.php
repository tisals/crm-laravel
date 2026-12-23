<?php

namespace App\Application\UseCases\Auth;

use App\Application\Exceptions\TwoFactorRequired;
use App\Application\Services\AuthAuditService;
use App\Application\Services\IdentidadTenantService;
use App\Application\Services\TelefonoNormalizador;
use App\Application\Services\TwoFactorService;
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
     * @param  string|null  $code      el codigo del segundo factor (lo manda el
     *                                cliente en el reintento).
     * @return array{token: string, access_token: string, usuario: array, user: array, apps: array, entidades: array, tenants: array, expires_at: string, two_factor: bool}|null
     *
     * @throws TwoFactorRequired cuando el usuario tiene segundo factor y falta
     *                           el codigo (o el codigo no sirve).
     */
    public function execute(string $email, ?string $password, string $ip, ?string $userAgent, ?string $requestId, bool $serviceAsserted = false, ?string $code = null, ?string $telefono = null): ?array
    {
        // The role travels with the user: the answer carries the name of
        // the role, so the broker does not have to ask again for it.
        $user = $this->buscarUsuario($email, $telefono);

        if (! $user) {
            $this->audit->log('token_exchange.failed', null, $ip, $userAgent, $requestId, [
                'reason' => 'user_not_found',
                // El dominio del correo: con el telefono no hay dominio, y
                // el numero NO se escribe en la auditoria.
                'email_domain' => str_contains($email, '@')
                    ? substr($email, strpos($email, '@') ?: 0)
                    : null,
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

        /*
         * El segundo factor (por correo). Solo en el camino de la contrasena:
         * el canje afirmado por servicio (el lanzamiento SSO) ya tiene la
         * identidad verificada por Mercury, y no hay contrasena que comparar.
         *
         * Sin codigo: se genera, se guarda hasheado y se manda por correo, y
         * el canje NO emite token (el cliente reintenta con el codigo).
         */
        if (! $serviceAsserted && $user->two_factor_enabled) {
            if ($code === null || trim($code) === '') {
                TwoFactorService::pedir($user);

                throw new TwoFactorRequired();
            }
            if (! TwoFactorService::verificar($user, $code)) {
                throw new TwoFactorRequired('El código no es válido o venció.');
            }
        }

        // Create Sanctum token with TTL configurable via env
        $ttl = (int) env('TOKEN_EXCHANGE_TTL', 3600);
        $expiresAt = now()->addSeconds($ttl);
        $token = $user->createToken('token-exchange', ['*'], $expiresAt)->plainTextToken;

        // The shape of the user for the SSO broker.
        //
        // It carries the ROLE: Mercury stores it in its snapshot of users
        // and the apps read it to know who administers them (Vesta asks
        // for the role of the session to decide whether the user sees all
        // the sessions or only its own). Without the role the broker kept
        // `rol_id = NULL` for EVERY user and the apps could not tell an
        // administrator from a common one.
        //
        // `name` is the field the broker reads (the CRM answers `nombres`
        // in some places and `nombre` in others; the broker reads `name`).
        $usuarioShape = [
            'id' => (int) $user->id,
            'email' => $user->email,
            'nombres' => $user->nombre,
            'name' => $user->nombre,
            'rol_id' => (int) $user->rol_id,
            'rol_nombre' => $user->rol?->nombre,
            'estado' => $user->estado,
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
            // El usuario tiene segundo factor: el broker (Mercury) no puede
            // guardar esta respuesta en su cache de canje (60 s), o el
            // siguiente login se saltaria el codigo.
            'two_factor' => (bool) $user->two_factor_enabled,
        ];
    }

    /**
     * The user behind the identifier: the phone when it came, the email
     * otherwise.
     *
     * A phone that is not a Colombian mobile finds nobody, and the answer
     * is the same as for an unknown email: no token, no hint about which
     * identifiers exist.
     */
    private function buscarUsuario(string $email, ?string $telefono): ?Usuario
    {
        $tel = trim((string) ($telefono ?? ''));

        if ($tel !== '') {
            $normalizado = TelefonoNormalizador::normalizar($tel);

            if ($normalizado === null) {
                return null;
            }

            return Usuario::with('rol')->where('telefono_normalizado', $normalizado)->first();
        }

        return Usuario::with('rol')->where('email', $email)->first();
    }
}
