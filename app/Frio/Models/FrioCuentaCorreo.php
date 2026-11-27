<?php

namespace App\Frio\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;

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
        'jornada_fin',
        'envios_por_hora',
        'rotacion',
        'usuario',
        'clave_cifrada',
        'remitente_email',
        'remitente_nombre',
        'remitente_titulo',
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
        'jornada_fin' => 'integer',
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
     * Whether a password is stored (it cannot be read back).
     */
    public function getClaveConfiguradaAttribute(): bool
    {
        return filled($this->clave_cifrada);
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
            && filled($this->clave_cifrada);
    }
}
