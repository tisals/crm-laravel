<?php

namespace App\Http\Controllers\API;

use App\Application\UseCases\Admin\ListUsersForSnapshotUseCase;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/admin/users/snapshot
 *
 * Flat user list for the mercurio SnapshotRefresher
 * (janus-apps-canonicalization D-D3 follow-up, 2026-10-15).
 *
 * Auth: Bearer Sanctum token. Requires rol_id=1 (SuperAdmin) or the
 * dedicated `mercurio-sync` rol once crm-laravel adds it.
 *
 * Response: `{success: true, data: [{id, email, name, estado, rol_id,
 * apps, entities, permissions}, ...]}`
 *
 * No pagination — mercurio expects one big list and runs every 60s.
 */
class AdminUserSnapshotController extends Controller
{
    use Concerns\ApiResponse;

    public function __construct(
        private ListUsersForSnapshotUseCase $useCase,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return $this->errorResponse('Unauthenticated.', 401);
        }

        // Only the SuperAdmin ROLE is allowed.
        //
        // Resolve it BY NAME, never by a hardcoded id: the roles are seeded
        // with auto-increment ids, so "SuperAdmin" is only id 1 on a
        // pristine database. Hardcoding `rol_id = 1` made this endpoint
        // answer 403 to the admin in every environment where the roles had
        // been created before (a re-seed, a restored dump, another app
        // creating roles first). FiltroTenantService::esSuperAdmin already
        // resolves the role by name; this is the same rule.
        $user->loadMissing('rol');

        if ($user->rol?->nombre !== 'SuperAdmin') {
            return $this->errorResponse('Forbidden: requires SuperAdmin.', 403);
        }

        $users = $this->useCase->execute();

        return $this->successResponse($users);
    }
}