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
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            email: $data['email'],
            password: $data['password'],
            code: $data['code'] ?? null,
        );
    }
}
