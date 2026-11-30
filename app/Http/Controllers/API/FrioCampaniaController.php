<?php

namespace App\Http\Controllers\API;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Http\Controllers\API\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The campaigns of the cold contact.
 *
 * This is the screen where the strategy is reviewed: the campaigns, their
 * steps and their copy, with the state of each step (draft, approved) and
 * the numbers of the funnel.
 */
class FrioCampaniaController extends Controller
{
    use ApiResponse;

    public function index(): JsonResponse
    {
        $campanias = FrioCampania::query()
            ->with(['cuentaCorreo', 'pipeline'])
            ->withCount(['pasos', 'suscriptores'])
            ->orderBy('nombre')
            ->get();

        return $this->successResponse($campanias);
    }

    public function show(FrioCampania $campania): JsonResponse
    {
        $campania->load(['cuentaCorreo', 'pipeline', 'pasos']);

        return $this->successResponse([
            'campania' => $campania,
            // The steps travel at the TOP level: the screen reads them from
            // there (they are also inside "campania" because they are a
            // loaded relation, but the contract of the detail is flat).
            'pasos' => $campania->pasos,
            'suscriptores' => [
                'total' => $campania->suscriptores()->count(),
                'institucionales' => $campania->suscriptores()
                    ->where('tipo_destinatario', 'institucional')->count(),
                'personas_naturales' => $campania->suscriptores()
                    ->where('tipo_destinatario', 'persona_natural')->count(),
                'requieren_autorizacion' => $campania->suscriptores()
                    ->where('autorizacion_estado', 'pendiente')->count(),
                'con_relacion_previa' => $campania->suscriptores()
                    ->where('base_legal', 'relacion_previa')->count(),
                'autorizados' => $campania->suscriptores()
                    ->where('autorizacion_estado', 'autorizado')->count(),
                'suprimidos' => $campania->suscriptores()
                    ->where('estado', 'suprimido')->count(),
                // The ones the copy CANNOT be written for: the sequence
                // talks about the autoevaluation and they do not have one
                // (they are not in the SG-SST register). Their message
                // does not go out: it would say "su autoevaluacion dio ".
                'sin_autoevaluacion' => $this->sinAutoevaluacion($campania),
            ],
            'eventos' => $this->resumenEventos($campania),
        ]);
    }

    /**
     * How many subscribers of the campaign cannot receive the sequence
     * because the copy needs their autoevaluation and they do not have
     * one.
     */
    private function sinAutoevaluacion(FrioCampania $campania): int
    {
        $necesita = $campania->pasos->contains(function (FrioPaso $paso): bool {
            return str_contains($paso->cuerpo, '{{calificacion}}')
                || str_contains($paso->asunto, '{{calificacion}}');
        });

        if (! $necesita) {
            return 0;
        }

        return $campania->suscriptores()
            ->where('calificacion', null)
            ->where('estado', '!=', 'suprimido')
            ->count();
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'max:120'],
            'codigo' => ['required', 'string', 'max:32', 'unique:frio_campania,codigo'],
            'marca' => ['nullable', 'string', 'max:80'],
            'dominio' => ['nullable', 'string', 'max:120'],
            'cuenta_correo_id' => ['nullable', 'integer', 'exists:frio_cuenta_correo,id'],
            'pipeline_id' => ['nullable', 'integer', 'exists:pipelines,id'],
            'objetivo' => ['nullable', 'string'],
            'tope_diario' => ['nullable', 'integer', 'min:1', 'max:900'],
            'requiere_autorizacion' => ['nullable', 'boolean'],
            'criterios' => ['nullable', 'array'],
            'diagnostico_url' => ['nullable', 'string', 'max:255'],
            'agenda_url' => ['nullable', 'string', 'max:255'],
        ]);

        $campania = FrioCampania::create($datos + ['activa' => false]);

        return $this->successResponse($campania, 201, 'Campaña creada.');
    }

    public function update(Request $request, FrioCampania $campania): JsonResponse
    {
        $datos = $request->validate([
            'nombre' => ['sometimes', 'string', 'max:120'],
            'marca' => ['nullable', 'string', 'max:80'],
            'dominio' => ['nullable', 'string', 'max:120'],
            'cuenta_correo_id' => ['nullable', 'integer', 'exists:frio_cuenta_correo,id'],
            'pipeline_id' => ['nullable', 'integer', 'exists:pipelines,id'],
            'objetivo' => ['nullable', 'string'],
            'tope_diario' => ['nullable', 'integer', 'min:1', 'max:900'],
            'requiere_autorizacion' => ['nullable', 'boolean'],
            'criterios' => ['nullable', 'array'],
            'diagnostico_url' => ['nullable', 'string', 'max:255'],
            'agenda_url' => ['nullable', 'string', 'max:255'],
        ]);

        $campania->update($datos);

        return $this->successResponse($campania->fresh(), 200, 'Campaña actualizada.');
    }

    /**
     * Activates the campaign. It only goes out if every step is approved
     * and the sending account is configured.
     */
    public function activar(FrioCampania $campania): JsonResponse
    {
        $pasos = $campania->pasos()->where('estado', 'borrador')->count();

        if ($pasos > 0) {
            return $this->errorResponse(
                "Quedan {$pasos} paso(s) sin aprobar. La campaña no se activa hasta que la copia este revisada.",
                422
            );
        }

        $cuenta = $campania->cuentaCorreo;

        if ($cuenta === null || ! $cuenta->estaConfigurada()) {
            return $this->errorResponse('La campaña no tiene una cuenta de correo lista (host, usuario, remitente y clave).', 422);
        }

        $campania->activa = true;
        $campania->save();

        return $this->successResponse($campania->fresh(), 200, 'Campaña activada.');
    }

    public function desactivar(FrioCampania $campania): JsonResponse
    {
        $campania->activa = false;
        $campania->save();

        return $this->successResponse($campania->fresh(), 200, 'Campaña desactivada.');
    }

    /**
     * The subscribers of a campaign, with the filters of the screen.
     */
    public function suscriptores(Request $request, FrioCampania $campania): JsonResponse
    {
        $consulta = FrioSuscriptor::query()
            ->where('campania_id', $campania->id)
            ->with(['entidad:id,nombre,identificacion', 'contacto:id,nombres,apellidos,email_contacto']);

        if ($estado = $request->query('estado')) {
            $consulta->where('estado', $estado);
        }

        if ($autorizacion = $request->query('autorizacion')) {
            $consulta->where('autorizacion_estado', $autorizacion);
        }

        if ($banda = $request->query('banda')) {
            $consulta->where('banda', $banda);
        }

        return $this->successResponse($consulta->orderBy('id')->paginate(50));
    }

    /**
     * @return array<string, int>
     */
    private function resumenEventos(FrioCampania $campania): array
    {
        $conteo = FrioEvento::query()
            ->where('campania_id', $campania->id)
            ->selectRaw('evento, COUNT(*) as total')
            ->groupBy('evento')
            ->pluck('total', 'evento');

        return [
            'correo_enviado' => (int) ($conteo[FrioEvento::CORREO_ENVIADO] ?? 0),
            'apertura' => (int) ($conteo[FrioEvento::APERTURA] ?? 0),
            'clic' => (int) ($conteo[FrioEvento::CLIC] ?? 0),
            'respuesta' => (int) ($conteo[FrioEvento::RESPUESTA] ?? 0),
            'baja' => (int) ($conteo[FrioEvento::BAJA] ?? 0),
        ];
    }
}
