<?php

namespace App\Application\UseCases\Usuario;

use App\Domain\Repositories\UsuarioRepositoryInterface;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the entities a user is assigned to in sync.
 *
 * The link (`entidad_usuario`) is what gives a user the apps of its brand:
 * a client reaches Vesta through the entity it is linked to. The form of
 * the user sends the whole list it wants WITH the user, instead of a
 * second round trip per entity: that one could fail half way (the user
 * was created but not linked) and the screen showed nothing.
 */
class SincronizarEntidadesUsuarioUseCase
{
    public function __construct(
        private UsuarioRepositoryInterface $repository,
    ) {}

    /**
     * @param  array<int, int>  $entidadIds
     */
    public function execute(int $usuarioId, array $entidadIds): void
    {
        $deseadas = array_values(array_unique(array_map('intval', $entidadIds)));

        $actuales = DB::table('entidad_usuario')
            ->where('usuario_id', $usuarioId)
            ->pluck('entidad_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        // The ones it does not have yet.
        foreach (array_diff($deseadas, $actuales) as $entidadId) {
            DB::table('entidad_usuario')->insertOrIgnore([
                'usuario_id' => $usuarioId,
                'entidad_id' => $entidadId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // The ones it had and no longer wants.
        foreach (array_diff($actuales, $deseadas) as $entidadId) {
            DB::table('entidad_usuario')
                ->where('usuario_id', $usuarioId)
                ->where('entidad_id', $entidadId)
                ->delete();
        }
    }
}
