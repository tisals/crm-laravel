<?php

namespace App\Frio\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One contact inside one campaign: where it is in the sequence, when it can
 * receive the next email and under which legal basis it is being contacted.
 *
 * This is the row that makes "keep sending until the contact does something"
 * work: the wait, the condition and the next step live here, per contact.
 */
class FrioSuscriptor extends Model
{
    use SoftDeletes;

    protected $table = 'frio_suscriptor';

    public const AUTORIZACION_NO_REQUERIDA = 'no_requerida';
    public const AUTORIZACION_PENDIENTE = 'pendiente';
    public const AUTORIZACION_AUTORIZADO = 'autorizado';
    public const AUTORIZACION_RECHAZADA = 'rechazada';
    public const AUTORIZACION_SUPRIMIDO = 'suprimido';

    public const ESTADO_ACTIVO = 'activo';
    public const ESTADO_PAUSADO = 'pausado';
    public const ESTADO_COMPLETADO = 'completado';
    public const ESTADO_SUPRIMIDO = 'suprimido';

    protected $fillable = [
        'campania_id',
        'entidad_id',
        'contacto_id',
        'tipo_destinatario',
        'base_legal',
        'autorizacion_estado',
        'motivo_clasificacion',
        'banda',
        'calificacion',
        'semaforo',
        'paso_actual_id',
        'proximo_paso_id',
        'proximo_envio_at',
        'primer_envio_at',
        'ultimo_envio_at',
        'envios_total',
        'estado',
        'excluido',
        'excluido_motivo',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'proximo_envio_at' => 'datetime',
        'primer_envio_at' => 'datetime',
        'ultimo_envio_at' => 'datetime',
        'envios_total' => 'integer',
        'calificacion' => 'float',
        'excluido' => 'boolean',
    ];

    public function campania()
    {
        return $this->belongsTo(FrioCampania::class, 'campania_id');
    }

    public function entidad()
    {
        return $this->belongsTo(\App\Models\Entidad::class, 'entidad_id');
    }

    public function contacto()
    {
        return $this->belongsTo(\App\Models\Contacto::class, 'contacto_id');
    }

    public function pasoActual()
    {
        return $this->belongsTo(FrioPaso::class, 'paso_actual_id');
    }

    /**
     * The cohort it belongs to: every step is relative to the group's start.
     */
    public function grupo()
    {
        return $this->belongsTo(FrioGrupo::class, 'grupo_id');
    }

    public function proximoPaso()
    {
        return $this->belongsTo(FrioPaso::class, 'proximo_paso_id');
    }

    public function eventos()
    {
        return $this->hasMany(FrioEvento::class, 'suscriptor_id');
    }

    /**
     * Whether the contact still has to authorize before the commercial
     * sequence starts.
     */
    public function esperaAutorizacion(): bool
    {
        return $this->autorizacion_estado === self::AUTORIZACION_PENDIENTE;
    }

    /**
     * Whether the contact may receive commercial emails.
     */
    public function puedeRecibirComercial(): bool
    {
        if ($this->estado !== self::ESTADO_ACTIVO) {
            return false;
        }

        if ($this->excluido) {
            return false;
        }

        return in_array($this->autorizacion_estado, [
            self::AUTORIZACION_NO_REQUERIDA,
            self::AUTORIZACION_AUTORIZADO,
        ], true);
    }

    /**
     * Whether the subscriber is marked as "do not write to this one
     * here".
     *
     * It is NOT a suppression: the person stays in the audience and
     * comes back when the mark is lifted.
     */
    public function estaExcluido(): bool
    {
        return (bool) $this->excluido;
    }
}
