<?php

namespace App\Http\Controllers\API;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\ResolverPlantillasService;
use App\Frio\Services\TokenTrackingService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * The tracking of the cold campaigns.
 *
 * The links of the sequence live on the BRAND's domain (so the email shows
 * the brand and not the CRM) and the site calls these endpoints to report
 * what happened. The token is signed with the APP_KEY: it identifies the
 * contact and the step, and it cannot be forged.
 *
 *   - `GET /frio/tracking/{token}`     the click (and the two links the law
 *                                        needs: the permission and the
 *                                        unsubscribe)
 *   - `GET /frio/tracking/{token}.gif` the open (the pixel)
 */
class FrioTrackingController extends Controller
{
    /**
     * A transparent 1x1 GIF (the pixel of the open).
     */
    private const PIXEL = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    public function __construct(
        private readonly TokenTrackingService $tokens,
        private readonly ResolverPlantillasService $resolver,
    ) {}

    /**
     * The click.
     */
    public function clic(string $token): JsonResponse
    {
        $datos = $this->tokens->verificar($token);

        if ($datos === null) {
            return response()->json(['ok' => false, 'error' => 'Token invalido'], 404);
        }

        $suscriptor = FrioSuscriptor::with(['entidad', 'contacto'])->find($datos['suscriptor_id']);

        if ($suscriptor === null) {
            return response()->json(['ok' => false, 'error' => 'Suscriptor no encontrado'], 404);
        }

        $campania = FrioCampania::find($suscriptor->campania_id);
        $tipo = $datos['tipo'];

        $this->registrar($suscriptor, $datos, FrioEvento::CLIC);

        // The unsubscribe: the suppression is immediate and forever.
        if ($tipo === TokenTrackingService::TIPO_BAJA) {
            $suscriptor->estado = FrioSuscriptor::ESTADO_SUPRIMIDO;
            $suscriptor->autorizacion_estado = FrioSuscriptor::AUTORIZACION_SUPRIMIDO;
            $suscriptor->save();

            if ($suscriptor->contacto !== null) {
                $suscriptor->contacto->estado = 'Suprimido';
                $suscriptor->contacto->save();
            }

            return response()->json([
                'ok' => true,
                'destino' => null,
                'mensaje' => 'Quedo registrado. No le escribimos mas.',
            ]);
        }

        // The permission: the commercial sequence may start.
        if ($tipo === TokenTrackingService::TIPO_AUTORIZAR) {
            $suscriptor->autorizacion_estado = FrioSuscriptor::AUTORIZACION_AUTORIZADO;
            $suscriptor->save();
        }

        return response()->json([
            'ok' => true,
            'destino' => $this->destino($suscriptor, $campania, $datos),
        ]);
    }

    /**
     * The open (the pixel).
     */
    public function apertura(string $token): Response
    {
        $datos = $this->tokens->verificar($token);

        if ($datos !== null) {
            $suscriptor = FrioSuscriptor::find($datos['suscriptor_id']);

            if ($suscriptor !== null) {
                $this->registrar($suscriptor, $datos, FrioEvento::APERTURA);
            }
        }

        return response(base64_decode(self::PIXEL), 200, [
            'Content-Type' => 'image/gif',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        ]);
    }

    /**
     * Records the event of the log.
     */
    private function registrar(FrioSuscriptor $suscriptor, array $datos, string $evento): void
    {
        FrioEvento::create([
            'campania_id' => $suscriptor->campania_id,
            'suscriptor_id' => $suscriptor->id,
            'entidad_id' => $suscriptor->entidad_id,
            'paso_id' => $datos['paso_id'] ?: null,
            'evento' => $evento,
            'ts' => now(),
            'meta' => ['tipo' => $datos['tipo']],
        ]);
    }

    /**
     * Where the click goes: the CTA of the step (with its placeholders
     * resolved) or the diagnostic of the campaign.
     */
    private function destino(FrioSuscriptor $suscriptor, ?FrioCampania $campania, array $datos): ?string
    {
        if ($campania === null) {
            return null;
        }

        $paso = FrioPaso::find($datos['paso_id']);

        if ($paso !== null && filled($paso->cta_url)) {
            $contenido = $this->resolver->resolver($paso, $suscriptor, $campania);

            return strtr($paso->cta_url, [
                '{{DIAGNOSTICO_LINK}}' => (string) ($campania->diagnostico_url ?? ''),
                '{{CALENDAR_LINK}}' => (string) ($campania->agenda_url ?? ''),
                '{{AUTORIZAR_LINK}}' => $contenido['cuerpo'] !== '' ? $contenido['cuerpo'] : '',
            ]);
        }

        return $campania->diagnostico_url;
    }
}
