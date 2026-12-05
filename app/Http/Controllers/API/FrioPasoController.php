<?php

namespace App\Http\Controllers\API;

use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\ResolverPlantillasService;
use App\Http\Controllers\API\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The steps of a sequence: the copy, the wait and the condition.
 *
 * The copy is edited here and approved here. Nothing goes out until it is
 * approved.
 */
class FrioPasoController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly ResolverPlantillasService $resolver,
    ) {}

    public function index(Request $request, int $campaniaId): JsonResponse
    {
        $pasos = FrioPaso::where('campania_id', $campaniaId)->orderBy('orden')->get();

        return $this->successResponse($pasos);
    }

    public function show(FrioPaso $paso): JsonResponse
    {
        return $this->successResponse($paso->load('campania'));
    }

    public function update(Request $request, FrioPaso $paso): JsonResponse
    {
        $datos = $request->validate([
            'tipo' => ['sometimes', 'in:autorizacion,comercial'],
            'espera_dias' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'condicion' => ['nullable', 'array'],
            'asunto' => ['sometimes', 'string', 'max:255'],
            'asunto_b' => ['nullable', 'string', 'max:255'],
            'asunto_c' => ['nullable', 'string', 'max:255'],
            'preheader' => ['nullable', 'string', 'max:255'],
            'cuerpo' => ['sometimes', 'string'],
            'cta_etiqueta' => ['nullable', 'string', 'max:120'],
            'cta_url' => ['nullable', 'string', 'max:255'],
            'etapa_destino' => ['nullable', 'string', 'max:120'],
        ]);

        // Editing an approved step sends it back to draft: what is approved
        // is what was read.
        if ($paso->estado === FrioPaso::ESTADO_APROBADO) {
            $datos['estado'] = FrioPaso::ESTADO_BORRADOR;
        }

        // The fingerprint of the copy is dropped by the MODEL when the copy
        // changes, so that a copy edited by hand is not overwritten by the
        // seed. It does not belong here: the rule is of the data, not of
        // this endpoint.
        $paso->update($datos);

        return $this->successResponse($paso->fresh(), 200, 'Paso actualizado.');
    }

    /**
     * Approves the copy of the step.
     */
    public function aprobar(FrioPaso $paso): JsonResponse
    {
        if (blank($paso->asunto) || blank($paso->cuerpo)) {
            return $this->errorResponse('El paso necesita asunto y cuerpo antes de aprobarse.', 422);
        }

        $paso->estado = FrioPaso::ESTADO_APROBADO;
        $paso->activo = true;
        $paso->save();

        return $this->successResponse($paso->fresh(), 200, 'Paso aprobado.');
    }

    /**
     * Sends the step back to draft.
     */
    public function rechazar(FrioPaso $paso): JsonResponse
    {
        $paso->estado = FrioPaso::ESTADO_BORRADOR;
        $paso->activo = false;
        $paso->save();

        return $this->successResponse($paso->fresh(), 200, 'Paso devuelto a borrador.');
    }

    /**
     * A preview of the copy with the placeholders of a real contact.
     *
     * The reviewer does not want to read a template: they want to read the
     * message that is going to go out. So the preview renders the copy
     * with the data of a REAL subscriber (its company, its autoevaluation
     * and its semaphore) and with the links that carry its own tracking
     * token, and it says whose message it is.
     *
     * When there is no subscriber to show, it falls back to sample values
     * (and says so).
     */
    public function preview(Request $request, FrioPaso $paso): JsonResponse
    {
        $datos = $request->validate([
            'suscriptor_id' => ['nullable', 'integer', 'exists:frio_suscriptor,id'],
        ]);

        $campania = $paso->campania;

        $suscriptor = null;

        if (($datos['suscriptor_id'] ?? null) !== null) {
            $suscriptor = FrioSuscriptor::with(['entidad', 'contacto'])->find($datos['suscriptor_id']);
        } else {
            // A real one, at random: the copy is read with real numbers.
            $suscriptor = FrioSuscriptor::with(['entidad', 'contacto'])
                ->where('campania_id', $campania->id)
                ->where('estado', FrioSuscriptor::ESTADO_ACTIVO)
                ->inRandomOrder()
                ->first();
        }

        if ($suscriptor === null) {
            $valores = $this->valoresDeEjemplo();

            return $this->successResponse([
                'asunto' => strtr($paso->asunto, $valores),
                'asunto_a' => strtr($paso->asuntoPara('a'), $valores),
                'asunto_b' => strtr($paso->asuntoPara('b'), $valores),
                'variante' => 'a',
                'preheader' => strtr((string) $paso->preheader, $valores),
                'cuerpo' => strtr($paso->cuerpo, $valores),
                'placeholders_vacios' => [],
                'muestra' => [
                    'real' => false,
                    'suscriptor_id' => null,
                    'nombre' => 'EMPRESA S.A.S.',
                    'email' => 'destinatario@empresa.com',
                ],
            ]);
        }

        $contenido = $this->resolver->resolver($paso, $suscriptor, $campania, max(0, (int) $paso->orden - 1));

        return $this->successResponse([
            'asunto' => $contenido['asunto'],
            // The reviewer has to see the OTHER subject too: it is the one a
            // part of the audience will get. Showing the chosen one twice
            // (which is what this did) hid the variant.
            'asunto_a' => $contenido['asuntos']['a'],
            'asunto_b' => $contenido['asuntos']['b'],
            'variante' => $contenido['variante'],
            'preheader' => $contenido['preheader'],
            'cuerpo' => $contenido['cuerpo'],
            // A message with a hole does not go out: the reviewer has to see
            // the hole BEFORE approving, not discover it in the log.
            'placeholders_vacios' => $contenido['placeholders_vacios'],
            'muestra' => [
                'real' => true,
                'suscriptor_id' => $suscriptor->id,
                'nombre' => (string) ($suscriptor->entidad?->nombre ?? ''),
                'email' => (string) ($suscriptor->contacto?->email_contacto ?? ''),
                'persona' => trim((string) ($suscriptor->contacto?->nombres ?? '').' '.(string) ($suscriptor->contacto?->apellidos ?? '')),
                'calificacion' => $suscriptor->calificacion,
                'semaforo' => $suscriptor->semaforo,
                'tipo_destinatario' => $suscriptor->tipo_destinatario,
            ],
        ]);
    }

    /**
     * The values used when there is no real subscriber to show.
     *
     * @return array<string, string>
     */
    private function valoresDeEjemplo(): array
    {
        return [
            '{{nombre}}' => 'Nombre Apellido',
            '{{email}}' => 'destinatario@empresa.com',
            '{{empresa}}' => 'EMPRESA S.A.S.',
            '{{calificacion}}' => '47,5',
            '{{semaforo}}' => 'Critico',
            '{{banda}}' => 'critico',
            '{{diagnostico_url}}' => 'https://sgrl.mintrabajo.gov.co/...',
            '{{DIAGNOSTICO_LINK}}' => 'https://tecnoinnsoft.com/diagnostico',
            '{{CALENDAR_LINK}}' => 'https://tecnoinnsoft.com/agenda',
            '{{AUTORIZAR_LINK}}' => 'https://tecnoinnsoft.com/autorizar?token=...',
            '{{UNSUBSCRIBE_LINK}}' => 'https://tecnoinnsoft.com/baja?token=...',
            '{{SENDER_NAME}}' => 'Equipo Tecnoinnsoft',
            '{{SENDER_TITLE}}' => 'Consultoria SG-SST',
            '{{remitente_email}}' => 'contacto@tecnoinnsoft.com',
            '{{entidad_id}}' => '123',
            '{{envios_total}}' => '3',
        ];
    }
}
