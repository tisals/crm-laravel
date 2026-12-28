<?php

namespace App\Http\Controllers\API;

use App\Application\Services\MergeEntidadesService;
use App\Http\Controllers\API\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Entidad;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * La unificacion de dos fichas que son la misma empresa.
 *
 * Dos fichas con el mismo NIT del registro son la misma empresa: una
 * sobrevive (la que tiene la forma juridica) y la otra se entierra. La
 * que sobrevive se queda con TODO: los contactos, las oportunidades y
 * la informacion del enriquecimiento que le falte.
 */
class FusionarEntidadController extends Controller
{
    use ApiResponse;

    public function __construct(
        private MergeEntidadesService $merge,
    ) {}

    /**
     * Unifica dos fichas.
     *
     * La ganadora absorbe a la perdedora: los contactos y las
     * oportunidades se mueven, y lo que la ganadora no tiene (el NIT con
     * digito de verificacion, el CIIU, la matricula, el dominio...) lo
     * hereda de la perdedora. La perdedora queda enterrada de forma suave
     * (se puede deshacer).
     */
    public function fusionar(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ganadora_id' => ['required', 'integer', 'min:1'],
            'perdedora_id' => ['required', 'integer', 'min:1', 'different:ganadora_id'],
        ]);

        $ganadoraId = (int) $data['ganadora_id'];
        $perdedoraId = (int) $data['perdedora_id'];

        foreach ([$ganadoraId => 'ganadora', $perdedoraId => 'perdedora'] as $id => $papel) {
            $entidad = Entidad::find($id);

            if ($entidad === null) {
                return $this->errorResponse("La ficha {$papel} no existe.", 404);
            }

            if ($entidad->trashed()) {
                return $this->errorResponse("La ficha {$papel} ya fue eliminada.", 409);
            }

            // El comercial solo unifica lo que tiene asignado: sin esto,
            // podria unificar su ficha con la de otro comercial y
            // quedarse con sus contactos y oportunidades.
            if (! $this->puedeVerEntidad($id)) {
                return $this->errorResponse(
                    "No tenés permisos para la ficha {$papel}: solo podés unificar las que tenés asignadas.",
                    403,
                );
            }
        }

        $resumen = $this->merge->aplicar($ganadoraId, $perdedoraId);

        return $this->successResponse([
            'ganadora_id' => $ganadoraId,
            'perdedora_id' => $perdedoraId,
            'resumen' => $resumen,
        ], 200, 'Las dos fichas quedaron unificadas.');
    }

    /**
     * Whether the authenticated user may work with this entity.
     *
     * Same rule as the rest of the directory: the comercial only reaches
     * the companies assigned to him.
     */
    private function puedeVerEntidad(int $entidadId): bool
    {
        $user = Auth::user();

        if (! $user) {
            return false;
        }

        if (! $user->relationLoaded('rol')) {
            $user->load('rol');
        }

        if ($user->rol?->nombre !== 'Comercial') {
            return true;
        }

        return DB::table('entidad_usuario')
            ->where('entidad_id', $entidadId)
            ->where('usuario_id', $user->id)
            ->exists();
    }

    /**
     * Ignora un par de duplicadas: un humano reviso el par y decidio que
     * NO son la misma empresa (el caso raro: la marca y su sociedad, que
     * comparten el NIT de la sociedad).
     *
     * El par queda marcado en las dos fichas y sale del filtro de
     * duplicadas: no vuelve a pedir la misma decision. Con
     * `revisar: false` se deshace (el dueño se arrepiente).
     */
    public function ignorarDuplicado(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nit' => ['required', 'string', 'max:32'],
            'revisar' => ['nullable', 'boolean'],
        ]);

        $nit = trim($data['nit']);
        $revisar = $data['revisar'] ?? true;

        $afectadas = DB::table('entidad')
            ->whereNull('deleted_at')
            ->where('nit', $nit)
            ->update(['nit_verificado_at' => $revisar ? now() : null]);

        return $this->successResponse([
            'nit' => $nit,
            'revisar' => $revisar,
            'entidades' => $afectadas,
        ], 200, $revisar
            ? 'El par de fichas quedo marcado como revisado.'
            : 'El par de fichas volvio a la lista de duplicadas.');
    }
}
