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
     * The category of the role: 'staff' or 'cliente'.
     *
     * It decides WHERE the access of the user comes from:
     *   - 'cliente': from the TENANT. The apps it reaches are the ones
     *     its entity has contracted (the way it was implemented at the
     *     beginning).
     *   - 'staff': from the USER. The apps it reaches are the ones
     *     assigned to it, one by one, in the menu of roles per app. The
     *     tenants of its entities do NOT give it apps: not every user has
     *     to reach every app.
     */
    public function categoriaDeRol(?string $rolNombre): string
    {
        if ($rolNombre === null || $rolNombre === '') {
            return 'staff';
        }

        $categoria = config('alcance.categoria_por_rol.'.$rolNombre);

        if ($categoria === 'cliente') {
            return 'cliente';
        }

        return 'staff';
    }

    /**
     * Whether the role of the user is a client (it inherits from its
     * tenant) or staff (its access is defined through the user).
     */
    public function esCliente(?string $rolNombre): bool
    {
        return $this->categoriaDeRol($rolNombre) === 'cliente';
    }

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
