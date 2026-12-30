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
     *
     * The plugin signs the payload with `wp_json_encode` (which does NOT escape the
     * slashes) and this side re-encodes the received array with `json_encode` (which
     * DOES escape them). When the payload has a URL in it (it always has: the site id),
     * the two strings differ and the signature never matched: every event was rejected
     * with 401 and dropped by the sender's queue.
     *
     * So the two valid encodings of the SAME payload are accepted. That is not a hole
     * in the signature: both strings are the HMAC of the same data with the shared
     * secret; it only tolerates how the slashes were written.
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

        $codificaciones = [
            (string) json_encode($sinFirma),
            (string) json_encode($sinFirma, JSON_UNESCAPED_SLASHES),
        ];

        foreach ($codificaciones as $codificacion) {
            $esperada = hash_hmac('sha256', $codificacion, $secreto);

            if (hash_equals($esperada, $firma)) {
                return true;
            }
        }

        return false;
    }
}
