<?php

namespace App\Http\Controllers\API;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\PlanCampanaService;
use App\Frio\Services\ProyeccionEnviosService;
use App\Http\Controllers\API\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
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
            // The funnel BY STEP: the campaign totals do not say which step
            // each number belongs to, and that is the question the screen
            // is asked ("how did step 2 go?").
            'metricas_paso' => $this->metricasPorPaso($campania),
            // The rhythm of the campaign: how fast its steps go out.
            'plan' => $this->planDe($campania),
        ]);
    }

    /**
     * The rhythm of the campaign: the working days between its steps, the
     * anchor and the ladder that comes out of them.
     *
     * @return array<string, mixed>
     */
    private function planDe(FrioCampania $campania): array
    {
        $servicio = app(PlanCampanaService::class);

        return [
            'activo' => $servicio->planActivo($campania),
            'intervalo_dias' => $campania->intervalo_dias,
            'fecha_inicio' => $campania->plan_fecha_inicio?->format('Y-m-d'),
            'orden_inicio' => $campania->plan_orden_inicio,
            'escalera' => $servicio->escalera($campania),
            // The volume of every day: what goes out and how many.
            'proyeccion' => app(ProyeccionEnviosService::class)->proyectar($campania),
        ];
    }

    /**
     * Sets the rhythm of the campaign.
     *
     * A pilot that has to close in days instead of weeks needs its steps
     * to go out faster. The plan says how many working days between them
     * and in which date the first step that still has people waiting goes
     * out; from there the ladder follows, one step at a time.
     *
     * Turning the plan off (`cada: null`) gives the campaign back the
     * wait of each step.
     */
    public function plan(Request $request, FrioCampania $campania): JsonResponse
    {
        $datos = $request->validate([
            'cada' => ['nullable', 'integer', 'min:1', 'max:30'],
            'inicio' => ['nullable', 'date'],
            'orden_ancla' => ['nullable', 'integer', 'min:1', 'max:99'],
        ]);

        $servicio = app(PlanCampanaService::class);

        if ($datos['cada'] === null) {
            $escalera = $servicio->desactivar($campania);
        } else {
            $escalera = $servicio->activar(
                $campania,
                (int) $datos['cada'],
                isset($datos['inicio']) ? Carbon::parse($datos['inicio']) : null,
                $datos['orden_ancla'] ?? null,
            );
        }

        return $this->successResponse([
            'plan' => $this->planDe($campania->fresh()),
            'escalera' => $escalera,
        ]);
    }

    /**
     * The funnel of each step: what went out, what was opened, what left.
     *
     * The campaign totals are one number for everything; a step that fails
     * (a copy with a hole, a mailbox that got rejected) is invisible in
     * them. Here every step says its own story.
     *
     * @return array<int, array<string, mixed>>
     */
    private function metricasPorPaso(FrioCampania $campania): array
    {
        $conteo = FrioEvento::query()
            ->where('campania_id', $campania->id)
            ->whereNotNull('paso_id')
            ->selectRaw('paso_id, evento, COUNT(*) as total')
            ->groupBy('paso_id', 'evento')
            ->get()
            // Indexed by step AND by event: the metric of a step reads the
            // number of each event of that step.
            ->groupBy('paso_id')
            ->map(fn ($eventos) => $eventos->pluck('total', 'evento'));

        // The subscribers that are WAITING for each step: the ones that
        // already got the previous step and have this one scheduled.
        //
        // The comparison uses the NOW OF THE APP, not SQL `NOW()`: the
        // database lives in UTC and the app in Bogota, five hours apart, so
        // asking SQL marked as ready the subscribers that still had hours of
        // wait. A step with 0 sent then looked broken instead of on schedule.
        $ahora = now();

        $pendientes = FrioSuscriptor::query()
            ->where('campania_id', $campania->id)
            ->where('estado', FrioSuscriptor::ESTADO_ACTIVO)
            ->whereNotNull('proximo_paso_id')
            ->selectRaw(
                'proximo_paso_id, COUNT(*) as total, '
                .'SUM(CASE WHEN proximo_envio_at IS NULL OR proximo_envio_at <= ? THEN 1 ELSE 0 END) as listos, '
                .'MIN(CASE WHEN proximo_envio_at > ? THEN proximo_envio_at END) as proximo',
                [$ahora, $ahora]
            )
            ->groupBy('proximo_paso_id')
            ->get()
            ->keyBy('proximo_paso_id');

        return $campania->pasos->map(function (FrioPaso $paso) use ($conteo, $pendientes): array {
            $del = $conteo[$paso->id] ?? collect();
            $espera = $pendientes[$paso->id] ?? null;

            return [
                'paso_id' => $paso->id,
                'orden' => $paso->orden,
                'asunto' => $paso->asunto,
                'estado' => $paso->estado,
                'enviados' => (int) ($del[FrioEvento::CORREO_ENVIADO] ?? 0),
                'aperturas' => (int) ($del[FrioEvento::APERTURA] ?? 0),
                'clics' => (int) ($del[FrioEvento::CLIC] ?? 0),
                'respuestas' => (int) ($del[FrioEvento::RESPUESTA] ?? 0),
                'bajas' => (int) ($del[FrioEvento::BAJA] ?? 0),
                'rebotes' => (int) ($del[FrioEvento::REBOTE] ?? 0),
                'contenido_incompleto' => (int) ($del[FrioEvento::CONTENIDO_INCOMPLETO] ?? 0),
                // The ones that are waiting for this step, and how many of
                // them could already go out (the others have a date).
                'pendientes' => (int) ($espera?->total ?? 0),
                'listos' => (int) ($espera?->listos ?? 0),
                // WHEN the ones that are not ready go out: the screen says
                // "105 · 17 dic" instead of a bare number.
                'proximo' => $espera?->proximo ? (string) $espera->proximo : null,
            ];
        })->all();
    }

    /**
     * WHO: the subscribers behind a number of the funnel.
     *
     * The screen shows totals and the owner asks the next question: who
     * are those? The bounces carry the reason in the event, the rest carry
     * the address and the company.
     */
    public function detalle(Request $request, FrioCampania $campania): JsonResponse
    {
        $datos = $request->validate([
            'tipo' => ['required', 'string', 'in:correo_enviado,apertura,clic,respuesta,baja,rebote,contenido_incompleto'],
            'paso_id' => ['nullable', 'integer'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $limite = (int) ($datos['limit'] ?? 50);

        $eventos = FrioEvento::query()
            ->where('campania_id', $campania->id)
            ->where('evento', $datos['tipo'])
            ->when(! empty($datos['paso_id']), fn ($query) => $query->where('paso_id', $datos['paso_id']))
            ->orderByDesc('ts')
            ->limit($limite)
            ->get();

        $suscriptores = FrioSuscriptor::with(['contacto', 'entidad'])
            ->whereIn('id', $eventos->pluck('suscriptor_id')->filter()->unique())
            ->get()
            ->keyBy('id');

        $pasos = FrioPaso::whereIn('id', $eventos->pluck('paso_id')->filter()->unique())
            ->get()
            ->keyBy('id');

        return $this->successResponse([
            'tipo' => $datos['tipo'],
            'total' => FrioEvento::where('campania_id', $campania->id)
                ->where('evento', $datos['tipo'])
                ->when(! empty($datos['paso_id']), fn ($query) => $query->where('paso_id', $datos['paso_id']))
                ->count(),
            'items' => $eventos->map(function (FrioEvento $evento) use ($suscriptores, $pasos): array {
                $suscriptor = $suscriptores[$evento->suscriptor_id] ?? null;
                $meta = is_array($evento->meta) ? $evento->meta : [];

                return [
                    'evento_id' => $evento->id,
                    'suscriptor_id' => $evento->suscriptor_id,
                    'email' => $suscriptor?->contacto?->email_contacto
                        ?? ($meta['email'] ?? null),
                    'empresa' => $suscriptor?->entidad?->nombre
                        ?? ($meta['empresa'] ?? null),
                    'paso_id' => $evento->paso_id,
                    'paso' => $pasos[$evento->paso_id]?->orden ?? null,
                    'asunto' => $pasos[$evento->paso_id]?->asunto ?? null,
                    'ts' => (string) $evento->ts,
                    // The bounce carries the SMTP answer, the rest say why.
                    'motivo' => $meta['motivo'] ?? null,
                    'codigo' => $meta['codigo'] ?? null,
                    'meta' => $meta,
                ];
            })->all(),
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
            ->with([
                'entidad:id,nombre,identificacion',
                'contacto:id,nombres,apellidos,email_contacto',
                'contacto.etiquetas:id,nombre,estado',
            ]);

        if ($estado = $request->query('estado')) {
            $consulta->where('estado', $estado);
        }

        if ($autorizacion = $request->query('autorizacion')) {
            $consulta->where('autorizacion_estado', $autorizacion);
        }

        if ($banda = $request->query('banda')) {
            $consulta->where('banda', $banda);
        }

        // The segment: the ones whose contact carries a label (the area
        // that answered the email). It is how a campaign picks the group
        // to write to next.
        if ($etiqueta = $request->query('etiqueta')) {
            $consulta->whereHas('contacto.etiquetas', function ($q) use ($etiqueta) {
                $q->where('etiquetas.nombre', $etiqueta);
            });
        }

        $paginador = $consulta->orderBy('id')->paginate(50)->through(function ($suscriptor) {
            // The labels at eye level: the screen shows them next to the
            // person without having to open the contact.
            $suscriptor->setAttribute('etiquetas', $suscriptor->contacto?->etiquetas ?? collect());

            return $suscriptor;
        });

        return $this->successResponse($paginador);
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
