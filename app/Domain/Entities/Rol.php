<?php

namespace App\Domain\Entities;

class Rol
{
    public function __construct(
        public int $id,
        public string $nombre,
        public string $estado = 'Activo',
        public ?int $created_by = null,
        public ?int $updated_by = null,
        public ?string $created_at = null,
        public ?string $updated_at = null,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            id: $data['id'],
            nombre: $data['nombre'],
            estado: $data['estado'] ?? 'Activo',
            created_by: $data['created_by'] ?? null,
            updated_by: $data['updated_by'] ?? null,
            created_at: $data['created_at'] ?? null,
            updated_at: $data['updated_at'] ?? null,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'estado' => $this->estado,
            // The role that manages an APP (the psychologist leader of the
            // BRP assistance): its scope is the whole client list of that
            // app, not the entities someone assigned to it. The form of the
            // user says so instead of promising the wrong thing.
            'alcance_app' => config('alcance.app_por_rol.'.$this->nombre),
            'created_by' => $this->created_by,
            'updated_by' => $this->updated_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
