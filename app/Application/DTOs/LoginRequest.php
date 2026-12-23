<?php

namespace App\Application\DTOs;

class LoginRequest
{
    public function __construct(
        public string $email,
        public string $password,
        // El codigo del segundo factor: va vacio en el primer intento (el
        // login responde que hace falta) y llega en el reintento.
        public ?string $code = null,
        // El telefono con el que la persona entra. Cuando llega, es EL
        // identificador (el correo puede venir vacio).
        public ?string $telefono = null,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            email: (string) ($data['email'] ?? ''),
            password: $data['password'],
            code: $data['code'] ?? null,
            telefono: $data['telefono'] ?? null,
        );
    }

    /**
     * The identifier of the person: the phone when it came, the email
     * otherwise.
     */
    public function identificador(): string
    {
        return trim($this->telefono ?? '') !== ''
            ? trim((string) $this->telefono)
            : trim($this->email);
    }
}
