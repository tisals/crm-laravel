<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class ApiAccessLogger
{
    public function handle(Request $request, Closure $next): Response
    {
        $startTime = microtime(true);

        // Procesar request
        $response = $next($request);

        // Calcular duración
        $duration = round((microtime(true) - $startTime) * 1000, 2);

        // Recopilar información de contexto
        $context = $this->buildContext($request, $response, $duration);

        // Loguear según el código de respuesta
        $this->logAccess($context);

        return $response;
    }

    private function buildContext(Request $request, Response $response, float $duration): array
    {
        // Identificar usuario/API key
        $userId = null;
        $userType = 'guest';
        $organizationId = null;

        // Si es Sanctum authenticated
        if ($request->user()) {
            $userId = $request->user()->id;
            $userType = 'usuario';
            $organizationId = $request->user()->id; // Los usuarios tienen acceso total
        }

        // Si es API Key
        if ($request->attributes->has('organization_id')) {
            $organizationId = $request->attributes->get('organization_id');
            $userType = 'api_key';
            $userId = 'api_key:'.$organizationId;
        }

        return [
            // Request info
            'method' => $request->method(),
            'path' => $request->path(),
            'full_url' => $request->fullUrl(),

            // Auth info
            'user_id' => $userId,
            'user_type' => $userType,
            'organization_id' => $organizationId,

            // Response info
            'status_code' => $response->getStatusCode(),
            'duration_ms' => $duration,

            // Request metadata
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'origin' => $request->header('Origin'),
        ];
    }

    private function logAccess(array $context): void
    {
        // Un log que no se puede escribir NUNCA puede tumbar la peticion: la
        // API respondio bien y el problema esta en el archivo de log. Sin
        // esto, el archivo diario del canal 'api' del dia (lo crea el
        // primero que escribe, y los loops del contenedor corren como root)
        // quedaba del root, PHP-FPM (www-data) no lo podia escribir, cada
        // peticion lanzaba una excepcion y la pagina de error se colgaba
        // hasta que nginx la cortaba a los 60 s: 504 en toda la API con la
        // aplicacion perfectamente sana.
        try {
            $statusCode = $context['status_code'];

            if ($statusCode >= 500) {
                // Error del servidor
                Log::error('API Error', $context);
            } elseif ($statusCode >= 400) {
                // Error del cliente (4xx)
                Log::warning('API Client Error', $context);
            } else {
                // Éxito (2xx, 3xx)
                Log::channel('api')->info('API Access', $context);
            }
        } catch (\Throwable $e) {
            // El log se perdio, la peticion no.
            error_log('api access log could not be written: '.$e->getMessage());
        }
    }
}
