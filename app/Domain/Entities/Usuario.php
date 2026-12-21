<?php

namespace App\Domain\Entities;

class Usuario
{
    public function __construct(
        public int $id,
        public string $nombre,
        public string $email,
        // El telefono con el que la persona puede entrar.
        public ?string $telefono = null,
        public ?string $password_hash = null,
        public ?int $rol_id = null,
        public string $estado = 'Activo',
        public ?int $created_by = null,
        public ?int $updated_by = null,
        public ?string $created_at = null,
        public ?string $updated_at = null,
        // The NAME of the role. The screens show it ("Comercial",
        // "Cliente") and without it every user looks like the same thing:
        // the picker of the entity used to label them all "Comercial".
        public ?string $rol_nombre = null,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            id: $data['id'],
            nombre: $data['nombre'],
            email: $data['email'],
            telefono: $data['telefono'] ?? null,
            password_hash: $data['password_hash'] ?? null,
            rol_id: $data['rol_id'],
            estado: $data['estado'] ?? 'Activo',
            created_by: $data['created_by'] ?? null,
            updated_by: $data['updated_by'] ?? null,
            created_at: $data['created_at'] ?? null,
            updated_at: $data['updated_at'] ?? null,
            rol_nombre: $data['rol_nombre'] ?? null,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'email' => $this->email,
            'telefono' => $this->telefono,
            'password_hash' => $this->password_hash,
            'rol_id' => $this->rol_id,
            'rol_nombre' => $this->rol_nombre,
            'estado' => $this->estado,
            'created_by' => $this->created_by,
            'updated_by' => $this->updated_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
