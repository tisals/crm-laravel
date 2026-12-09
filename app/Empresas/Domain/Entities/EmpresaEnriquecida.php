<?php

namespace App\Empresas\Domain\Entities;

/**
 * PR3 of `complementar-entidad` — entity-empresa-enrichment D1.
 *
 * Pure-PHP value object for the final enrichment payload (post-Habeas
 * filter) that the application service persists into the `entidad` table.
 * Lives in `Domain/Entities` with zero framework dependencies — strictly
 * `final` and `readonly` so it can be passed across the queue boundary
 * safely.
 *
 * Per design §3 / §11 the canonical fields are:
 *   razon_social, nit, numero_empleados, ciiu_codigo, ciiu_codigos,
 *   ciiu_descripcion, clase_riesgo_num (1..5), clase_riesgo_desc,
 *   sector_economico, camara_comercio, matricula,
 *   fuente_origen (socrata|rues|manual), enriquecido_at
 *   (ISO 8601), enriquecimiento_hash (64-char SHA-256 hex).
 */
final class EmpresaEnriquecida
{
    private const VALID_FUENTES = ['socrata', 'rues', 'manual'];
    private const VALID_CLASES = [1, 2, 3, 4, 5];

    public function __construct(
        public readonly string $razon_social,
        public readonly string $nit,
        public readonly int $numero_empleados,
        public readonly string $ciiu_codigo,
        public readonly string $ciiu_descripcion,
        public readonly ?int $clase_riesgo_num,
        public readonly string $clase_riesgo_desc,
        public readonly string $sector_economico,
        public readonly string $fuente_origen,
        public readonly string $enriquecido_at,
        public readonly string $enriquecimiento_hash,
        /**
         * Every registered economic activity (primary first). A company can
         * have up to FOUR; the risk class is resolved against all of them.
         *
         * @var array<int, string>
         */
        public readonly array $ciiu_codigos = [],
        /** The chamber of commerce the company is registered in. */
        public readonly string $camara_comercio = '',
        /** The commercial registry number ("matricula mercantil"). */
        public readonly string $matricula = '',
        /** The legal form ("SOCIEDAD COMERCIAL", "LTDA"...). */
        public readonly string $tipo_sociedad = '',
        /** The legal form in words ("SOCIEDADES POR ACCIONES SIMPLIFICADAS SAS"). */
        public readonly string $organizacion_juridica = '',
        /** The acronym the company trades under. */
        public readonly string $sigla = '',
        /** The legal representative, as the registry publishes the name. */
        public readonly string $representante_legal = '',
        /** The document of the legal representative (may be a passport). */
        public readonly string $representante_legal_id = '',
        /**
         * The registry's own state of the registration: ACTIVA, CANCELADA,
         * "MATRICULA NUEVA, CONSTITUCION POR TRASLADO"...
         *
         * A company that is not active is still enriched: the CRM needs
         * to know it is gone, so it can deactivate it instead of losing
         * effort on it.
         */
        public readonly string $estado_registro = '',
    ) {}

    /**
     * Build an enrichment payload from the array shape the MCP server
     * returns (or that the cache layer hydrates from a previous run).
     *
     * Validates:
     *   - `fuente_origen` is socrata|rues|manual
     *   - `clase_riesgo_num` is 1..5 (Decreto 768/2022 ARL classes)
     *   - `enriquecimiento_hash` is a 64-char lowercase hex string
     *
     * @throws \InvalidArgumentException on any validation failure.
     */
    public static function fromArray(array $data): self
    {
        $razon_social = trim((string) ($data['razon_social'] ?? ''));
        $nit = trim((string) ($data['nit'] ?? ''));
        $ciiu_codigo = trim((string) ($data['ciiu_codigo'] ?? ''));
        $ciiu_codigos = self::parseCiius($data['ciiu_codigos'] ?? [], $ciiu_codigo);
        $ciiu_descripcion = trim((string) ($data['ciiu_descripcion'] ?? ''));
        $clase_riesgo_desc = trim((string) ($data['clase_riesgo_desc'] ?? ''));
        $sector_economico = trim((string) ($data['sector_economico'] ?? ''));
        $camara_comercio = trim((string) ($data['camara_comercio'] ?? ''));
        $matricula = trim((string) ($data['matricula'] ?? ''));
        $tipo_sociedad = trim((string) ($data['tipo_sociedad'] ?? ''));
        $organizacion_juridica = trim((string) ($data['organizacion_juridica'] ?? ''));
        $sigla = trim((string) ($data['sigla'] ?? ''));
        $representante_legal = trim((string) ($data['representante_legal'] ?? ''));
        $representante_legal_id = trim((string) ($data['representante_legal_id'] ?? ''));
        $estado_registro = trim((string) ($data['estado_matricula'] ?? $data['estado_registro'] ?? ''));
        $fuente_origen = trim((string) ($data['fuente_origen'] ?? ''));
        $enriquecido_at = trim((string) ($data['enriquecido_at'] ?? ''));
        $enriquecimiento_hash = trim((string) ($data['enriquecimiento_hash'] ?? ''));
        $numero_empleados = (int) ($data['numero_empleados'] ?? 0);
        $clase_riesgo_num = array_key_exists('clase_riesgo_num', $data) && $data['clase_riesgo_num'] !== null
            ? (int) $data['clase_riesgo_num']
            : null;

        if ($fuente_origen === '' || !in_array($fuente_origen, self::VALID_FUENTES, true)) {
            throw new \InvalidArgumentException(sprintf(
                'fuente_origen must be one of [%s]; got "%s".',
                implode(', ', self::VALID_FUENTES),
                $fuente_origen
            ));
        }

        // The risk class is nullable: the Decreto 768/2022 assigns a class to
        // an ACTIVITY, so an activity the table does not list has no class —
        // the rest of the payload (NIT, employees, CIIU, sector) is still
        // valid and must not be dropped.
        if ($clase_riesgo_num !== null && !in_array($clase_riesgo_num, self::VALID_CLASES, true)) {
            throw new \InvalidArgumentException(sprintf(
                'clase_riesgo_num must be one of [%s]; got %d.',
                implode(', ', self::VALID_CLASES),
                $clase_riesgo_num
            ));
        }

        if (!preg_match('/^[0-9a-f]{64}$/', $enriquecimiento_hash)) {
            throw new \InvalidArgumentException(sprintf(
                'enriquecimiento_hash must be a 64-char lowercase hex string; got length %d.',
                strlen($enriquecimiento_hash)
            ));
        }

        return new self(
            razon_social: $razon_social,
            nit: $nit,
            numero_empleados: $numero_empleados,
            ciiu_codigo: $ciiu_codigo,
            ciiu_descripcion: $ciiu_descripcion,
            clase_riesgo_num: $clase_riesgo_num,
            clase_riesgo_desc: $clase_riesgo_desc,
            sector_economico: $sector_economico,
            fuente_origen: $fuente_origen,
            enriquecido_at: $enriquecido_at,
            enriquecimiento_hash: $enriquecimiento_hash,
            ciiu_codigos: $ciiu_codigos,
            camara_comercio: $camara_comercio,
            matricula: $matricula,
            tipo_sociedad: $tipo_sociedad,
            organizacion_juridica: $organizacion_juridica,
            sigla: $sigla,
            representante_legal: $representante_legal,
            representante_legal_id: $representante_legal_id,
            estado_registro: $estado_registro,
        );
    }

    /**
     * Normalise the list of registered activities.
     *
     * A company can register up to FOUR economic activities. The primary one
     * always comes first; the rest keep the order the registry gave them.
     * Codes that are not a 4-digit CIIU are dropped.
     *
     * @param  mixed  $raw       The list (array or comma-separated string).
     * @param  string $primario  The primary CIIU, always kept.
     * @return array<int, string>
     */
    private static function parseCiius(mixed $raw, string $primario): array
    {
        $items = is_array($raw) ? $raw : explode(',', (string) $raw);

        $codes = [];

        foreach ($items as $item) {
            $code = trim((string) $item);

            if (preg_match('/^\d{4}$/', $code) !== 1) {
                continue;
            }

            if (!in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        $primario = trim($primario);

        if (preg_match('/^\d{4}$/', $primario) === 1) {
            array_unshift($codes, $primario);
            $codes = array_values(array_unique($codes));
        }

        return $codes;
    }
}