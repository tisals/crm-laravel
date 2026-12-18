<?php

namespace App\Application\Services;

/**
 * The scope that comes from the ROLE itself.
 *
 * A role can be bound to an APP: whoever holds it reaches the clients of
 * that app (the psychologist leader of the BRP assistance reaches the
 * companies that have Vesta contracted, not the whole directory).
 *
 * The binding lives in `config/alcance.php` and is read from here, so the
 * three places that need it (the scope of the queries, the apps of the
 * user and the permissions of the app) answer the SAME question.
 *
 * Without it, the only scope that applied to a role that is neither
 * "Comercial" nor a house brand was NO scope at all, and the psychologist
 * of the program would have seen the whole directory.
 */
class AlcanceRolService
{
    /**
     * The app slug the role manages, or null when it manages none.
     */
    public function appDeRol(?string $rolNombre): ?string
    {
        if ($rolNombre === null || $rolNombre === '') {
            return null;
        }

        $slug = config('alcance.app_por_rol.'.$rolNombre);

        return is_string($slug) && $slug !== '' ? $slug : null;
    }

    /**
     * Whether the role manages an app.
     */
    public function manejaUnaApp(?string $rolNombre): bool
    {
        return $this->appDeRol($rolNombre) !== null;
    }
}
