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
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        private readonly \App\Frio\Services\BoletinService $boletin,
    ) {}

    /**
     * The click.
     *
     * Two kinds of caller: the SITE (which reports the click) and a PERSON
     * who clicks the link of the email. The first one wants JSON; the
     * second one wants to land on the page the link promises. A JSON in the
     * face of a person who just clicked "dejar de recibir estos mensajes" is
     * a broken promise of another kind.
     */
    public function clic(Request $request, string $token): JsonResponse|RedirectResponse|Response
    {
        $datos = $this->tokens->verificar($token);

        if ($datos === null) {
            // Un enlace que no sirve no se puede confirmar con un "Listo.":
            // se dice que el enlace no vale (y el sitio recibe el JSON).
            return response()->json(['ok' => false, 'error' => 'Token invalido'], 404);
        }

        $suscriptor = FrioSuscriptor::with(['entidad', 'contacto'])->find($datos['suscriptor_id']);

        if ($suscriptor === null) {
            return response()->json(['ok' => false, 'error' => 'Suscriptor no encontrado'], 404);
        }

        $campania = FrioCampania::find($suscriptor->campania_id);
        $tipo = $datos['tipo'];

        $this->registrar($suscriptor, $datos, $this->eventoDe($datos));

        // The unsubscribe: the suppression is immediate and forever.
        if ($tipo === TokenTrackingService::TIPO_BAJA) {
            $suscriptor->estado = FrioSuscriptor::ESTADO_SUPRIMIDO;
            $suscriptor->autorizacion_estado = FrioSuscriptor::AUTORIZACION_SUPRIMIDO;
            $suscriptor->save();

            if ($suscriptor->contacto !== null) {
                $suscriptor->contacto->estado = 'Suprimido';
                $suscriptor->contacto->save();
            }

            return $this->responder($request, 200, [
                'ok' => true,
                'destino' => null,
                'mensaje' => 'Quedo registrado. No le escribimos mas.',
            ], confirmacion: 'Listo. No le escribimos mas.');
        }

        // The permission: the commercial sequence may start.
        if ($tipo === TokenTrackingService::TIPO_AUTORIZAR) {
            $suscriptor->autorizacion_estado = FrioSuscriptor::AUTORIZACION_AUTORIZADO;
            $suscriptor->save();
        }

        // The bulletin: the click IS the consent to keep writing. The
        // footer of every message says that further communications need
        // it, so the person is authorized AND added to the bulletin
        // campaign (the list is its subscribers).
        if ($tipo === TokenTrackingService::TIPO_BOLETIN) {
            $suscriptor->autorizacion_estado = FrioSuscriptor::AUTORIZACION_AUTORIZADO;
            $suscriptor->save();

            $apuntado = $this->boletin->suscribir($suscriptor);

            if ($apuntado === null) {
                return $this->responder($request, 200, [
                    'ok' => true,
                    'destino' => null,
                    'mensaje' => 'Quedo registrado. El boletin todavia no esta disponible.',
                ], confirmacion: 'Quedo registrado. El boletin todavia no esta disponible.');
            }

            return $this->responder($request, 200, [
                'ok' => true,
                'destino' => $campania?->boletin_url,
                'mensaje' => 'Quedo apuntado al boletin.',
            ], destino: $campania?->boletin_url, confirmacion: 'Quedo apuntado al boletin. Gracias.');
        }

        return $this->responder($request, 200, [
            'ok' => true,
            'destino' => $this->destino($suscriptor, $campania, $datos),
        ], null);
    }

    /**
     * Answers the SITE with JSON and a PERSON with the page.
     *
     * @param  array<string, mixed>  $datos
     */
    private function responder(Request $request, int $estado, array $datos, ?string $destino = null, ?string $confirmacion = null): JsonResponse|RedirectResponse|Response
    {
        // El one-click (el POST del cliente de correo) nunca recibe una
        // pagina: el cliente espera un 200 y nada mas. Ni una redireccion
        // ni una vista.
        if (! $this->esNavegador($request) || $request->isMethod('POST')) {
            return response()->json($datos, $estado);
        }

        if ($destino !== null && $destino !== '') {
            return redirect()->away($destino);
        }

        return response()->view('frio.tracking', [
            'confirmacion' => $confirmacion ?? 'Listo.',
        ], $estado);
    }

    /**
     * Whether the caller is a person browsing (and not the site).
     */
    private function esNavegador(Request $request): bool
    {
        return str_contains(strtolower((string) $request->header('Accept')), 'text/html');
    }

    /**
     * The event that the link leaves behind.
     *
     * A baja is NOT a clic. The panel counts the two apart (the person
     * who answers is a lead, the one who leaves is a loss), and the
     * unsubscribe used to be counted as a click: the number of bajas of
     * the campaign was structurally zero and the clicks were inflated.
     *
     * @param  array<string, mixed>  $datos
     */
    private function eventoDe(array $datos): string
    {
        if (($datos['tipo'] ?? null) === TokenTrackingService::TIPO_BAJA) {
            return FrioEvento::BAJA;
        }

        return FrioEvento::CLIC;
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
            $dominio = (string) ($campania->dominio ?: 'tecnoinnsoft.com');

            // The CTA of a step can be one of the tracked links (the
            // permission, the bulletin). They are resolved to their TRACKING
            // url: the click has to be recorded before the person lands
            // anywhere. Leaving the placeholder literal sent the person to
            // a url that does not exist.
            return strtr($paso->cta_url, [
                '{{DIAGNOSTICO_LINK}}' => (string) ($campania->diagnostico_url ?? ''),
                '{{CALENDAR_LINK}}' => (string) ($campania->agenda_url ?? ''),
                '{{CONTESTAR_LINK}}' => $this->mailtoDeRespuesta($campania),
                '{{AUTORIZAR_LINK}}' => $this->tokens->url($suscriptor, TokenTrackingService::TIPO_AUTORIZAR, $dominio),
                '{{BOLETIN_LINK}}' => $this->tokens->url($suscriptor, TokenTrackingService::TIPO_BOLETIN, $dominio),
            ]);
        }

        return $campania->diagnostico_url;
    }

    /**
     * The mailto of the FIRST ask: the campaign asks for ONE WORD and the
     * button opens the mail client with the subject ready.
     */
    private function mailtoDeRespuesta(FrioCampania $campania): string
    {
        $cuenta = $campania->cuentaCorreo;
        $destino = (string) ($cuenta?->reply_to ?: $cuenta?->remitente_email ?: '');

        if ($destino === '') {
            return '';
        }

        $asunto = 'Contestar: Captar, Contestar, Seguimiento o Presupuestos';

        return 'mailto:'.$destino.'?subject='.rawurlencode($asunto);
    }
}
