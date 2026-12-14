<?php

namespace App\Infrastructure\Webhook;

use App\Models\Entidad;

/**
 * Builds the receiver-facing snapshot for Contract B
 * (`entidades.snapshot.sync`).
 *
 * The receiver is `fastapi-backend/services/entidades_snapshot_sync.py`
 * in the Mercury repository. It reads the snapshot keys below and writes
 * them into the `mercurio_entidades_snapshot` mirror columns.
 *
 * The entity is read from the Eloquent model (not the domain entity)
 * because the domain entity does not carry `email` / `telefono`.
 */
class EntidadSnapshotBuilder
{
    /**
     * Values the receiver accepts for `tipo_persona`.
     */
    private const TIPO_PERSONA_ENUM = ['Natural', 'Juridica'];

    /**
     * Build the snapshot for an entity.
     *
     * @return array<string, mixed>
     */
    public function build(Entidad $entidad): array
    {
        return [
            'id' => (int) $entidad->id,
            'nombre' => (string) $entidad->nombre,
            'nombre_comercial' => $entidad->nombre_comercial,
            'tipo_persona' => $this->tipoPersona($entidad),
            'identificacion' => $entidad->identificacion,
            'email_principal' => $entidad->email,
            'telefono_principal' => $entidad->telefono,
            'direccion_principal' => $entidad->direccion,
            'dominio' => $entidad->dominio,
            // The business status travels as-is: 'is_active' is a lossy
            // projection of it ('Prospecto' -> 0, everything else -> 1), so
            // the receiver cannot rebuild the exact value from it.
            'estado' => (string) ($entidad->estado ?? ''),
            'is_active' => $this->isActive($entidad),
            // There is no `relaciones` relation or table in this schema, so
            // the counter stays at zero rather than being guessed.
            'relaciones_count' => 0,
            'contactos_count' => $this->count($entidad, 'contactos'),
            'oportunidades_count' => $this->count($entidad, 'oportunidades'),
            'usuarios_count' => $this->count($entidad, 'usuarios'),
            'deleted_at' => $entidad->deleted_at?->toIso8601String(),
        ];
    }

    /**
     * Normalise the entity's `tipo_persona` to the receiver's enum.
     *
     * The receiver rejects anything outside `Natural|Juridica`, so an
     * unknown or empty value falls back to `Juridica`.
     */
    private function tipoPersona(Entidad $entidad): string
    {
        $value = trim((string) ($entidad->tipo_persona ?? ''));

        if ($value === '') {
            return 'Juridica';
        }

        $normalized = ucfirst(mb_strtolower($value));

        return in_array($normalized, self::TIPO_PERSONA_ENUM, true)
            ? $normalized
            : 'Juridica';
    }

    /**
     * Map the entity's business status to the receiver's `is_active`.
     *
     * `entidad.estado` is a business-status enum (`Prospecto`, `Cliente`,
     * `Propia`, `Activo`), not a boolean. A prospect is not yet an active
     * tenant; every other status is one.
     */
    private function isActive(Entidad $entidad): int
    {
        $estado = trim((string) ($entidad->estado ?? ''));

        if ($estado === '') {
            return 0;
        }

        return mb_strtolower($estado) === 'prospecto' ? 0 : 1;
    }

    /**
     * Count a relation of the entity.
     *
     * @param  'contactos'|'oportunidades'|'usuarios'  $relation
     */
    private function count(Entidad $entidad, string $relation): int
    {
        try {
            return (int) $entidad->{$relation}()->count();
        } catch (\Throwable) {
            // A missing relation must never break the emission.
            return 0;
        }
    }
}
