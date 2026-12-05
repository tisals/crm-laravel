<?php

namespace App\Frio\Services;

/**
 * Decides the legal basis of a cold contact, BEFORE any email goes out.
 *
 * The Colombian data protection law (Ley 1581 de 2012) does not treat every
 * email the same, and neither does the SIC's doctrine:
 *
 *   - The institutional contacts of a company — a role mailbox published for
 *     commercial interaction (`ventas@`, `sst@`, `info@`, a switchboard) —
 *     are B2B data. The SIC's Concepto Radicado 23-571469 puts them out of
 *     the scope of the law for commercial contact.
 *   - The personal data of a natural person — the legal representative's
 *     mailbox, a coordinator's personal cell — needs the owner's prior
 *     authorization. The first contact may only be strictly informative: it
 *     asks for the authorization and offers a free opt-out.
 *
 * Being published in a public register is NOT enough on its own: the SIC
 * has repeated that a datum published on the internet or in a directory is
 * not automatically "public data" under the law.
 *
 * So every contact is classified, and the reason that produced the
 * classification is kept with it (auditable).
 */
class ClasificarDestinatarioService
{
    public const TIPO_INSTITUCIONAL = 'institucional';
    public const TIPO_PERSONA_NATURAL = 'persona_natural';

    public const BASE_B2B = 'b2b_institucional';
    public const BASE_REGISTRO_PUBLICO = 'persona_natural_registro_publico';
    public const BASE_RELACION_PREVIA = 'relacion_previa';

    public const AUTORIZACION_NO_REQUERIDA = 'no_requerida';
    public const AUTORIZACION_PENDIENTE = 'pendiente';

    /**
     * Mailboxes that belong to the company, not to a person.
     */
    private const ROLES = [
        'admin', 'administracion', 'administrativo', 'contacto', 'info', 'informacion',
        'ventas', 'comercial', 'comercializacion', 'sst', 'salud', 'seguridad',
        'coordinacion', 'coordinador', 'rrhh', 'talento', 'humano', 'pymes',
        'proveedores', 'proveedor', 'finanzas', 'contabilidad', 'facturacion',
        'gerencia', 'direccion', 'sistemas', 'ti', 'tecnologia', 'soporte',
        'helpdesk', 'help', 'noreply', 'no-reply', 'postmaster', 'dpo', 'privacidad',
        'prensa', 'comunicacion', 'calidad', 'produccion', 'operaciones', 'logistica',
        'juridico', 'legal', 'compliance', 'auditoria',
    ];

    /**
     * Free mail providers: the domain says nothing about who the mailbox
     * belongs to, so the local part is what decides.
     */
    private const PROVEEDORES_GRATUITOS = [
        'gmail.com', 'hotmail.com', 'outlook.com', 'yahoo.com', 'yahoo.es',
        'live.com', 'msn.com', 'icloud.com', 'me.com', 'aol.com',
        'protonmail.com', 'proton.me', 'gmx.com', 'mail.com',
    ];

    /**
     * Classify a contact.
     *
     * @param  string  $email          The destination mailbox.
     * @param  string  $nombreContacto The name of the person (when known).
     * @param  string  $nombreEntidad  The name of the company.
     * @param  string|null $dominioEntidad The company's own domain.
     * @param  bool    $relacionPrevia  Whether there is already a commercial
     *                                  relationship with the contact (a lead
     *                                  that is already in the CRM).
     * @return array{tipo_destinatario:string,base_legal:string,autorizacion_estado:string,motivo:string}
     */
    public function clasificar(
        string $email,
        string $nombreContacto = '',
        string $nombreEntidad = '',
        ?string $dominioEntidad = null,
        bool $relacionPrevia = false,
        bool $entidadEsPersonaNatural = false,
    ): array {
        $email = trim($email);
        $local = $this->parteLocal($email);
        $dominio = $this->parteDominio($email);

        if ($relacionPrevia) {
            // A prior relationship says NOTHING about whether the recipient
            // is a natural person: an existing company is still a company.
            // Marking every known contact as "persona_natural" made the
            // campaign report 2.202 natural persons that do not exist (they
            // are all juridical persons), and a report that lies about the
            // data is worthless in an audit.
            $esPersona = $entidadEsPersonaNatural;

            return [
                'tipo_destinatario' => $esPersona
                    ? self::TIPO_PERSONA_NATURAL
                    : self::TIPO_INSTITUCIONAL,
                'base_legal' => self::BASE_RELACION_PREVIA,
                'autorizacion_estado' => self::AUTORIZACION_NO_REQUERIDA,
                'motivo' => 'Ya existe una relacion comercial previa con esta '
                    .($esPersona ? 'persona natural' : 'empresa')
                    .': no requiere una nueva autorizacion.',
            ];
        }

        // The row itself is a natural person (a person registered as an
        // employer): their data is personal data, whatever the mailbox
        // looks like.
        if ($entidadEsPersonaNatural) {
            return [
                'tipo_destinatario' => self::TIPO_PERSONA_NATURAL,
                'base_legal' => self::BASE_REGISTRO_PUBLICO,
                'autorizacion_estado' => self::AUTORIZACION_PENDIENTE,
                'motivo' => 'La entidad registrada es una persona natural: sus datos son datos personales (Ley 1581).',
            ];
        }

        // The mailbox belongs to the company's own domain.
        if ($dominioEntidad && $dominio && $this->mismoDominio($dominio, $dominioEntidad)) {
            return [
                'tipo_destinatario' => self::TIPO_INSTITUCIONAL,
                'base_legal' => self::BASE_B2B,
                'autorizacion_estado' => self::AUTORIZACION_NO_REQUERIDA,
                'motivo' => 'El correo pertenece al dominio propio de la empresa ('.$dominioEntidad.'): es un canal institucional B2B.',
            ];
        }

        // A role mailbox on a free provider: still a company channel.
        if ($this->esRol($local)) {
            return [
                'tipo_destinatario' => self::TIPO_INSTITUCIONAL,
                'base_legal' => self::BASE_B2B,
                'autorizacion_estado' => self::AUTORIZACION_NO_REQUERIDA,
                'motivo' => 'El correo es un buzon funcional/rol ('.$local.'@'.$dominio.'), no una direccion personal.',
            ];
        }

        // The mailbox carries the person's name.
        if ($nombreContacto !== '' && $this->contieneNombre($local, $nombreContacto)) {
            return [
                'tipo_destinatario' => self::TIPO_PERSONA_NATURAL,
                'base_legal' => self::BASE_REGISTRO_PUBLICO,
                'autorizacion_estado' => self::AUTORIZACION_PENDIENTE,
                'motivo' => 'El correo corresponde a una persona natural ('.$nombreContacto.'): requiere autorizacion previa.',
            ];
        }

        // The company name is in the mailbox: institutional even on a free
        // provider (admon@, contacto@, sst@).
        if ($nombreEntidad !== '' && ($this->contieneNombre($local, $nombreEntidad) || $this->pareceBuzonDeLaEmpresa($local, $nombreEntidad))) {
            return [
                'tipo_destinatario' => self::TIPO_INSTITUCIONAL,
                'base_legal' => self::BASE_B2B,
                'autorizacion_estado' => self::AUTORIZACION_NO_REQUERIDA,
                'motivo' => 'El buzon esta a nombre de la empresa ('.$nombreEntidad.'), no de una persona.',
            ];
        }

        // Anything else on a free provider with a personal-looking mailbox:
        // the law's default is the conservative one.
        if (in_array($dominio, self::PROVEEDORES_GRATUITOS, true) && ! $this->esRol($local)) {
            return [
                'tipo_destinatario' => self::TIPO_PERSONA_NATURAL,
                'base_legal' => self::BASE_REGISTRO_PUBLICO,
                'autorizacion_estado' => self::AUTORIZACION_PENDIENTE,
                'motivo' => 'Correo en dominio gratuito con formato personal: se trata como dato de persona natural (Ley 1581).',
            ];
        }

        return [
            'tipo_destinatario' => self::TIPO_PERSONA_NATURAL,
            'base_legal' => self::BASE_REGISTRO_PUBLICO,
            'autorizacion_estado' => self::AUTORIZACION_PENDIENTE,
            'motivo' => 'No hay evidencia de que el buzon sea institucional: se aplica el criterio conservador de la Ley 1581.',
        ];
    }

    /**
     * Whether a mailbox looks like a role mailbox.
     */
    private function esRol(string $local): bool
    {
        $local = $this->normalizar($local);

        if ($local === '') {
            return false;
        }

        // info-ti, sst2, ventas.co, contacto_empresa…
        $partes = preg_split('/[^a-z0-9]+/', $local) ?: [];
        $partes = array_filter($partes, fn ($p) => $p !== '');

        foreach ($partes as $parte) {
            if (in_array($parte, self::ROLES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the mailbox carries the tokens of the given name.
     */
    private function contieneNombre(string $local, string $nombre): bool
    {
        $tokens = $this->tokens($nombre);
        $tokensLocal = $this->tokens($local);

        if ($tokens === [] || $tokensLocal === []) {
            return false;
        }

        $coincidencias = count(array_intersect($tokens, $tokensLocal));

        // One token (a surname, usually) is enough: "garcia@gmail.com" with
        // the name "Juan Garcia".
        return $coincidencias > 0;
    }

    /**
     * Whether the mailbox carries the company: "secretariaasadero@" for
     * "ASADEROS EL LLANERAZO" is the company's channel, not a person's.
     */
    private function pareceBuzonDeLaEmpresa(string $local, string $nombreEmpresa): bool
    {
        $local = $this->normalizar($local);

        foreach ($this->tokens($nombreEmpresa) as $token) {
            if (strlen($token) < 5) {
                continue;
            }

            // "secretariaasadero@" for "ASADEROS": the mailbox carries the
            // stem of the name, not the name itself.
            $raiz = rtrim($token, 's');

            if (strlen($raiz) >= 5 && str_contains($local, $raiz)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The words of a text, without accents and without the short ones.
     *
     * The text is split BEFORE the separators are removed: "Juan Garcia
     * Lopez" is three words, not one.
     *
     * @return array<int, string>
     */
    private function tokens(string $texto): array
    {
        $partes = preg_split('/[^a-z0-9]+/', $this->sinAcentos($texto), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($partes, fn ($p) => strlen($p) >= 3)));
    }

    /**
     * Lowercase, without accents.
     */
    private function sinAcentos(string $texto): string
    {
        return strtr(mb_strtolower(trim($texto)), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u',
            'ñ' => 'n', 'ç' => 'c',
        ]);
    }

    private function normalizar(string $texto): string
    {
        return preg_replace('/[^a-z0-9@.\-_]/', '', $this->sinAcentos($texto)) ?? '';
    }

    private function parteLocal(string $email): string
    {
        $pos = strrpos($email, '@');

        return $pos === false ? $email : substr($email, 0, $pos);
    }

    private function parteDominio(string $email): string
    {
        $pos = strrpos($email, '@');

        return $pos === false ? '' : strtolower(substr($email, $pos + 1));
    }

    private function mismoDominio(string $dominio, string $dominioEntidad): bool
    {
        $dominio = $this->sinWww($dominio);
        $dominioEntidad = $this->sinWww($dominioEntidad);

        return $dominio !== '' && $dominio === $dominioEntidad;
    }

    private function sinWww(string $dominio): string
    {
        $dominio = strtolower(trim($dominio));

        return str_starts_with($dominio, 'www.') ? substr($dominio, 4) : $dominio;
    }
}
