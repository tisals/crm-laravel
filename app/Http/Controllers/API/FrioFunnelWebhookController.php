<?php

namespace App\Http\Controllers\API;

use App\Frio\Services\ProcesarEventoFunnelService;
use App\Http\Controllers\API\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The events of the TIS funnel (the digital diagnostic).
 *
 * The plugin signs the payload with an HMAC-SHA256 and the CRM verifies it:
 * without the signature nobody can make the CRM believe that a company
 * registered for the diagnostic.
 *
 * The endpoint is public (the site is the caller) and it is the place where
 * the CONSENT is recorded: whoever registers for the diagnostic accepted
 * to be contacted, and the tax id says which company it was.
 */
class FrioFunnelWebhookController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly ProcesarEventoFunnelService $procesador,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $payload = $request->json()->all();

        if (! $this->firmaValida($payload)) {
            return $this->errorResponse('Firma invalida', 401);
        }

        $evento = (string) ($payload['evento'] ?? '');

        $resultado = $this->procesador->procesar($evento, (array) ($payload['datos'] ?? []));

        // The standard envelope of the CRM: `{ success, data }`.
        return $this->successResponse($resultado);
    }

    /**
     * Verifies the HMAC-SHA256 signature of the payload.
     *
     * The secret is shared with the plugin (`crm_webhook_secreto`).
     */
    private function firmaValida(array $payload): bool
    {
        $secreto = (string) config('services.tis.webhook_secret', '');

        if ($secreto === '') {
            // Without a secret configured there is nothing to verify
            // against: the events are not accepted (fail closed).
            return false;
        }

        $firma = (string) ($payload['firma'] ?? '');

        if ($firma === '') {
            return false;
        }

        $sinFirma = $payload;
        unset($sinFirma['firma']);

        $esperada = hash_hmac('sha256', (string) json_encode($sinFirma), $secreto);

        return hash_equals($esperada, $firma);
    }
}
