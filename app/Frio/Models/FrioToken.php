<?php

namespace App\Frio\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A token of a tracking link (see TokenTrackingService).
 *
 * The token is opaque: it says nothing about the contact, and it is only
 * useful to the one who has the row.
 */
class FrioToken extends Model
{
    protected $table = 'frio_token';

    protected $fillable = [
        'token',
        'suscriptor_id',
        'paso_id',
        'tipo',
    ];

    protected $casts = [
        'suscriptor_id' => 'integer',
        'paso_id' => 'integer',
    ];
}
