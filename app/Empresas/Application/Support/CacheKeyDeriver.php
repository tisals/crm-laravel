<?php

namespace App\Empresas\Application\Support;

/**
 * PR3 of `complementar-entidad` — entity-empresa-enrichment D-cache.
 *
 * Centralised cache-key derivation for the enrichment pipeline so
 * downstream layers cannot drift on key shape. The shape is:
 *
 *     empresa_enrichment:termino:{sha256(strtolower(trim($termino)))}
 *
 * The key is the LOOKUP TERM — the company's legal name (or its tax id),
 * never the domain: the national registry matches companies by name and
 * publishes no domain at all. Only 69% of the entities carry a domain but
 * 100% carry a legal name, and keying by domain left a third of the
 * directory without cache (and without de-duplication).
 *
 * The helper is intentionally a stateless static class — pure function
 * over its input — so it can be reused by the application service,
 * the job dispatcher, and any future invalidation logic without
 * pulling in Laravel facades (Dependency Inversion).
 *
 * @see design.md §6 (cache contract)
 */
final class CacheKeyDeriver
{
    private const NAMESPACE = 'empresa_enrichment:termino:';

    /**
     * Compute the canonical cache key for a lookup term.
     */
    public static function derive(string $termino): string
    {
        $normalised = strtolower(trim($termino));

        return self::NAMESPACE . hash('sha256', $normalised);
    }
}