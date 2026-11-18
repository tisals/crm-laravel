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
     * Queue the enrichment job for an entity that carries a domain.
     *
     * The job is dispatched right after the write, which is already
     * committed (the repository's create/update are single INSERT/UPDATE
     * statements outside an explicit transaction). The job carries the domain
     * in its constructor, so it does not depend on reading the row back.
     */
    protected function dispatchEnrichment(mixed $entidad): void
    {
        try {
            $dominio = $this->dominioOf($entidad);

            if ($dominio === null) {
                return;
            }

            $this->dispatchEnrichmentFor((int) $entidad->id, $dominio);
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
    protected function dispatchEnrichmentFor(int $entidadId, string $dominio): void
    {
        try {
            EnriquecerEmpresaJob::dispatch($entidadId, $dominio);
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
}
