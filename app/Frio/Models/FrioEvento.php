<?php

namespace App\Frio\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The event log of a campaign: what happened, to whom and when.
 *
 * It is the single source of truth for the metrics (sent, opened, clicked,
 * replied, unsubscribed) and for the automatic stage promotion: no metric
 * has to be reconstructed from the history of the CRM.
 */
class FrioEvento extends Model
{
    protected $table = 'frio_evento';

    public const CORREO_ENVIADO = 'correo_enviado';
    public const APERTURA = 'apertura';
    public const CLIC = 'clic';
    public const RESPUESTA = 'respuesta';
    public const BAJA = 'baja';
    public const AGENDA = 'agenda';
    public const DIAGNOSTICO = 'diagnostico';
    public const REBOTE = 'rebote';

    /**
     * The message was NOT sent because the copy needs data the
     * subscriber does not have (its autoevaluation, for example).
     */
    public const CONTENIDO_INCOMPLETO = 'contenido_incompleto';

    protected $fillable = [
        'campania_id',
        'suscriptor_id',
        'entidad_id',
        'paso_id',
        'evento',
        'ts',
        'meta',
    ];

    protected $casts = [
        'ts' => 'datetime',
        'meta' => 'array',
    ];

    public function campania()
    {
        return $this->belongsTo(FrioCampania::class, 'campania_id');
    }

    public function suscriptor()
    {
        return $this->belongsTo(FrioSuscriptor::class, 'suscriptor_id');
    }

    public function entidad()
    {
        return $this->belongsTo(\App\Models\Entidad::class, 'entidad_id');
    }

    public function paso()
    {
        return $this->belongsTo(FrioPaso::class, 'paso_id');
    }
}
