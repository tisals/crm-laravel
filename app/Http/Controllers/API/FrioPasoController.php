<?php

namespace App\Http\Controllers\API;

use App\Frio\Models\FrioPaso;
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
     */
    public function preview(Request $request, FrioPaso $paso): JsonResponse
    {
        $datos = $request->validate([
            'entidad_id' => ['nullable', 'integer', 'exists:entidad,id'],
        ]);

        $valores = [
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

        $entidadId = $datos['entidad_id'] ?? null;

        if ($entidadId !== null) {
            $entidad = \App\Models\Entidad::find($entidadId);

            if ($entidad !== null) {
                $valores['{{empresa}}'] = (string) $entidad->nombre;
                $valores['{{entidad_id}}'] = (string) $entidad->id;
            }
        }

        return $this->successResponse([
            'asunto' => strtr($paso->asunto, $valores),
            'asunto_b' => strtr((string) $paso->asunto_b, $valores),
            'preheader' => strtr((string) $paso->preheader, $valores),
            'cuerpo' => strtr($paso->cuerpo, $valores),
        ]);
    }
}
