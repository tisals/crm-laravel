<?php

namespace App\Frio\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A mailbox that does not exist.
 *
 * The bounce of a cold campaign arrives by EMAIL (to the sender's
 * inbox) and says that the address does not exist. Without this record
 * the campaign writes to it again on the next step, and the big campaign
 * picks it up again from the spreadsheet.
 *
 * The record is of the MAILBOX: the same address is in more than one
 * company of the directory, and a dead mailbox is dead for all of them.
 *
 * @property int $id
 * @property string $email
 * @property string|null $codigo
 * @property string|null $motivo
 * @property int $veces
 * @property \Illuminate\Support\Carbon|null $marcado_at
 */
class EmailRebote extends Model
{
    protected $table = 'email_rebote';

    protected $fillable = [
        'email',
        'codigo',
        'motivo',
        'veces',
        'marcado_at',
    ];

    protected $casts = [
        'veces' => 'integer',
        'marcado_at' => 'datetime',
    ];

    /**
     * The mailbox that does not exist, normalized (lowercase).
     */
    public static function normalizar(string $email): string
    {
        return strtolower(trim($email));
    }
}
