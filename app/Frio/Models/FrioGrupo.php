<?php

namespace App\Frio\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A cohort of contacts that enters the sequence together.
 *
 * Every step of the sequence is relative to the group's start (day 0, 2,
 * 5, 7, 9), so the whole group moves with the same rhythm. Two groups
 * work in parallel; when they finish, the next one starts.
 */
class FrioGrupo extends Model
{
    protected $table = 'frio_grupo';

    protected $fillable = [
        'campania_id',
        'numero',
        'inicio_at',
        'estado',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'inicio_at' => 'date',
        'numero' => 'integer',
    ];

    public function campania()
    {
        return $this->belongsTo(FrioCampania::class, 'campania_id');
    }

    public function suscriptores()
    {
        return $this->hasMany(FrioSuscriptor::class, 'grupo_id');
    }

    /**
     * The day of the group (day 0 is the start date).
     */
    public function diaActual(): int
    {
        return (int) now()->startOfDay()->diffInDays($this->inicio_at->startOfDay());
    }
}
