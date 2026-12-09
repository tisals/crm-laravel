<?php

namespace App\Frio\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;

/**
 * A sending account (SMTP).
 *
 * The password lives encrypted with the APP_KEY and is WRITE-ONLY: the
 * screen that edits the account never reads it back, it can only be
 * rewritten. `clave_cifrada` is never serialized to the API.
 */
class FrioCuentaCorreo extends Model
{
    use SoftDeletes;

    protected $table = 'frio_cuenta_correo';

    protected $fillable = [
        'nombre',
        'host',
        'puerto',
        'tope_diario',
        'jornada_inicio',
        'jornada_inicio_min',
        'jornada_fin',
        'jornada_fin_min',
        'envios_por_hora',
        'rotacion',
        'usuario',
        'clave_cifrada',
        'remitente_email',
        'remitente_nombre',
        'remitente_titulo',
        'reply_to',
        'activa',
        'created_by',
        'updated_by',
    ];

    protected $hidden = ['clave_cifrada'];

    /**
     * `clave_configurada` is the only thing the screen needs to know about
     * the password: whether there is one. The accessor is NOT serialized
     * unless it is appended, so it is declared here (the encrypted value
     * itself stays hidden).
     */
    protected $appends = ['clave_configurada'];

    protected $casts = [
        'activa' => 'boolean',
        'puerto' => 'integer',
        'tope_diario' => 'integer',
        'jornada_inicio' => 'integer',
        'jornada_inicio_min' => 'integer',
        'jornada_fin' => 'integer',
        'jornada_fin_min' => 'integer',
        'envios_por_hora' => 'integer',
    ];

    public function campanias()
    {
        return $this->hasMany(FrioCampania::class, 'cuenta_correo_id');
    }

    /**
     * Encrypt the password with the APP_KEY.
     */
    public function setClaveAttribute(?string $plain): void
    {
        if ($plain === null || $plain === '') {
            $this->attributes['clave_cifrada'] = null;

            return;
        }

        $this->attributes['clave_cifrada'] = Crypt::encryptString($plain);
    }

    /**
     * The decrypted password. Only the sending job uses it.
     */
    public function clave(): ?string
    {
        if (blank($this->clave_cifrada)) {
            return null;
        }

        try {
            return Crypt::decryptString($this->clave_cifrada);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Whether the password is stored AND can be read back.
     *
     * A stored password that does not decrypt is NOT a configured
     * password: it happens when the APP_KEY changes after the password was
     * saved, and the account then looks ready on the screen while every
     * send fails. Saying the truth here is what stops the engine from
     * trying.
     */
    public function getClaveConfiguradaAttribute(): bool
    {
        return $this->clave() !== null;
    }

    /**
     * Whether the account is ready to send.
     */
    public function estaConfigurada(): bool
    {
        return $this->activa
            && filled($this->host)
            && filled($this->usuario)
            && filled($this->remitente_email)
            && $this->clave() !== null;
    }

    /**
     * The name of the mailer of THIS account.
     *
     * Every account gets its OWN mailer (and its own SMTP session): the
     * transport of Symfony keeps the connection open with the credentials
     * it authenticated with, so a single shared mailer would make the
     * second mailbox of the day send through the session of the first
     * one (the provider refuses it: "553 Sender address rejected: not
     * owned by user") and every email of the day would leave through the
     * same mailbox, eating its daily cap.
     *
     * The name carries a fingerprint of EVERYTHING that identifies the
     * connection (the host, the port, the user and the encrypted
     * password): if any of them changes, the name changes with it and
     * the transport is rebuilt with the new credentials (the worker is a
     * long running process and caches the mailer by name). With only the
     * password in the fingerprint, changing the host or the user left
     * the worker sending with the OLD ones.
     */
    public function nombreMailer(): string
    {
        $huella = hash('sha256', implode('|', [
            (string) $this->host,
            (string) $this->puerto,
            (string) $this->usuario,
            (string) $this->clave_cifrada,
        ]));

        return 'frio_'.$this->id.'_'.substr($huella, 0, 10);
    }

    /**
     * Points a mailer at THIS account and returns its name.
     *
     * The credentials are decrypted here and never leave the process.
     */
    public function configurarMailer(): string
    {
        $nombre = $this->nombreMailer();

        config(['mail.mailers.'.$nombre => [
            'transport' => 'smtp',
            'host' => $this->host,
            'port' => (int) $this->puerto,
            'encryption' => (int) $this->puerto === 465 ? 'ssl' : 'tls',
            'username' => $this->usuario,
            'password' => $this->clave(),
            'timeout' => 30,
        ]]);

        // The mailer of the PREVIOUS credentials stays cached in the
        // worker, with its SMTP session open (and the account of the
        // provider counting that connection). When the credentials
        // change, the old one is purged: its name is known because it is
        // the one this account had the last time it sent.
        $anterior = Cache::get('frio:mailer:'.$this->id);

        if (is_string($anterior) && $anterior !== $nombre) {
            Mail::purge($anterior);
        }

        if ($anterior !== $nombre) {
            Cache::put('frio:mailer:'.$this->id, $nombre, 3600);
        }

        return $nombre;
    }
}
