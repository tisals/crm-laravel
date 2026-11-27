<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A holiday: a day that is not a working day.
 *
 * The calendar of Colombia is rebuilt every year by `crm:frio-calendario`
 * (the dates are DERIVED from the rules, so the command does not need a
 * hand-made list), and anybody can correct a date: the table is the
 * calendar.
 */
class Festivo extends Model
{
    protected $table = 'festivo';

    protected $fillable = [
        'fecha',
        'nombre',
        'pais',
        'tipo',
    ];

    protected $casts = [
        'fecha' => 'date',
    ];
}
