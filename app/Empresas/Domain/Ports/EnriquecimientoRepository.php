<?php

namespace App\Empresas\Domain\Ports;

use App\Empresas\Domain\Entities\EmpresaEnriquecida;
use App\Models\Entidad;

/**
 * PR3 of `complementar-entidad` — entity-empresa-enrichment D-port.
 *
 * Persistence contract for the enrichment data. The data lives in the
 * `entidad` table itself (the enrichment completes the entity's own
 * fields), so there is NO annex table: the front reads the company data
 * from the record it already consumes.
 *
 * Implementations:
 *   - `EloquentEnriquecimientoRepository` — production
 *   - (PR4) fakes for unit tests
 */
interface EnriquecimientoRepository
{
    /**
     * Write the resolved enrichment payload onto the entity.
     */
    public function upsert(int $entidadId, EmpresaEnriquecida $data): void;

    /**
     * Read the entity that carries the enrichment, or null when it does
     * not exist.
     */
    public function findByEntidadId(int $entidadId): ?Entidad;

    /**
     * Return the cached candidates array (from the most recent homonimia
     * event) for `$entidadId`. Empty array when no candidates are pending
     * selection.
     *
     * @return array<int, array<string, mixed>>
     */
    public function candidatos(int $entidadId): array;

    /**
     * Convenience check: returns true iff the entity carries the
     * `enrichment_status` value 'needs_selection'.
     */
    public function needsSelection(int $entidadId): bool;

    /**
     * Persist the homonimia candidate list and move the entity to the
     * 'needs_selection' state.
     *
     * @param array<int, array<string, mixed>> $candidatos
     */
    public function recordNeedsSelection(int $entidadId, array $candidatos): void;

    /**
     * Move the entity to the 'failed' state — the company could not be
     * found in the registry.
     *
     * Without this the entity would stay 'pending' and the front could not
     * tell "nobody looked at it" from "it is not there", and the manual
     * search screen would never be offered.
     */
    public function markFailed(int $entidadId): void;

    /**
     * Move the entity to the 'skipped' state — a person decided to leave
     * the company as it is (the registry does not have it, and the CRM's
     * own data is good enough).
     *
     * It is the difference between "nobody looked at it" and "we looked
     * and it stays like this": the front stops offering it for retry.
     */
    public function markSkipped(int $entidadId): void;
}