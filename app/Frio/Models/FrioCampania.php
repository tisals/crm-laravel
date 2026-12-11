<?php

namespace App\Frio\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\CRM\Models\Pipeline;

/**
 * A cold contact campaign: a brand, a sending account, a goal, a pipeline
 * and the rules of the game (the daily cap, the audience criteria).
 */
class FrioCampania extends Model
{
    use SoftDeletes;

    protected $table = 'frio_campania';

    protected $fillable = [
        'nombre',
        'codigo',
        'marca',
        'dominio',
        'cuenta_correo_id',
        'pipeline_id',
        'objetivo',
        'tope_diario',
        'requiere_autorizacion',
        'criterios',
        'diagnostico_url',
        'agenda_url',
        'boletin_url',
        'activa',
        'created_by',
        'updated_by',
        'intervalo_dias',
        'plan_fecha_inicio',
        'plan_orden_inicio',
    ];

    protected $casts = [
        'activa' => 'boolean',
        'requiere_autorizacion' => 'boolean',
        'criterios' => 'array',
        'tope_diario' => 'integer',
        'intervalo_dias' => 'integer',
        'plan_fecha_inicio' => 'date',
        'plan_orden_inicio' => 'integer',
    ];

    public function pasos()
    {
        return $this->hasMany(FrioPaso::class, 'campania_id')->orderBy('orden');
    }

    public function suscriptores()
    {
        return $this->hasMany(FrioSuscriptor::class, 'campania_id');
    }

    public function cuentaCorreo()
    {
        return $this->belongsTo(FrioCuentaCorreo::class, 'cuenta_correo_id');
    }

    public function pipeline()
    {
        return $this->belongsTo(Pipeline::class, 'pipeline_id');
    }

    public function eventos()
    {
        return $this->hasMany(FrioEvento::class, 'campania_id');
    }
}
