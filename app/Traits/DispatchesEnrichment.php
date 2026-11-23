<?php

namespace App\Traits;

use App\Empresas\Infrastructure\Jobs\EnriquecerEmpresaJob;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * PR5 of `complementar-entidad` — after-commit dispatch of the enrichment
 * job.
 *
 * Mirrors `DispatchesWebhooks`: the enrichment is a side effect that must
 * never break the operation that triggered it, and it accepts both Domain
 * Entities (`App\Domain\Entities\Entidad`) and Eloquent models.
 */
trait DispatchesEnrichment
{
    /**
     * Queue the enrichment job for an entity that can be looked up.
     *
     * The job is dispatched right after the write, which is already
     * committed (the repository's create/update are single INSERT/UPDATE
     * statements outside an explicit transaction). The job carries the
     * lookup term in its constructor, so it does not depend on reading the
     * row back.
     *
     * The term is the domain when there is one and the legal name
     * otherwise: the registry matches by name and has no domain, and only
     * 69% of the entities carry a domain while 100% carry a name.
     */
    protected function dispatchEnrichment(mixed $entidad): void
    {
        try {
            $termino = $this->dominioOf($entidad) ?? $this->nombreOf($entidad);

            if ($termino === null) {
                return;
            }

            $this->dispatchEnrichmentFor((int) $entidad->id, $termino);
        } catch (Throwable $e) {
            // The enrichment is a side effect — it must not fail the write.
            Log::warning('Enrichment dispatch falló (no crítico)', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Queue the enrichment job for an entity id + domain.
     *
     * Used by the update path, where the trigger is the payload: reading the
     * entity back would go through the read connection, which does not see
     * the row while the write is still inside a transaction.
     */
    protected function dispatchEnrichmentFor(int $entidadId, string $termino): void
    {
        try {
            EnriquecerEmpresaJob::dispatch($entidadId, $termino);
        } catch (Throwable $e) {
            // The enrichment is a side effect — it must not fail the write.
            Log::warning('Enrichment dispatch falló (no crítico)', [
                'error' => $e->getMessage(),
                'entidad_id' => $entidadId,
            ]);
        }
    }

    /**
     * The entity's domain, normalised (null when empty).
     */
    protected function dominioOf(mixed $entidad): ?string
    {
        $dominio = null;

        if ($entidad instanceof \App\Domain\Entities\Entidad) {
            $dominio = $entidad->dominio;
        } elseif ($entidad instanceof \App\Models\Entidad) {
            $dominio = $entidad->dominio;
        }

        if ($dominio === null) {
            return null;
        }

        $dominio = trim((string) $dominio);

        return $dominio === '' ? null : $dominio;
    }

    /**
     * The entity's legal name, normalised (null when empty).
     *
     * The national registry matches companies by name and publishes no
     * domain at all, so the name is the term that actually finds the
     * company. Only 69% of the entities carry a domain but 100% carry a
     * legal name.
     */
    protected function nombreOf(mixed $entidad): ?string
    {
        $nombre = null;

        if ($entidad instanceof \App\Domain\Entities\Entidad) {
            $nombre = $entidad->nombre;
        } elseif ($entidad instanceof \App\Models\Entidad) {
            $nombre = $entidad->nombre;
        }

        if ($nombre === null) {
            return null;
        }

        $nombre = trim((string) $nombre);

        return $nombre === '' ? null : $nombre;
    }
}
