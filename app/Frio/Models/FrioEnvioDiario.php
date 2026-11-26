<?php

namespace App\Frio\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How many emails an account sent on a day.
 *
 * The cap (900/day for a Hostinger plan that allows 1.000) is per ACCOUNT,
 * and each tenant has its own account: the cap is per tenant.
 */
class FrioEnvioDiario extends Model
{
    protected $table = 'frio_envio_diario';

    protected $fillable = [
        'cuenta_correo_id',
        'fecha',
        'enviados',
    ];

    protected $casts = [
        'fecha' => 'date',
        'enviados' => 'integer',
    ];

    public function cuentaCorreo()
    {
        return $this->belongsTo(FrioCuentaCorreo::class, 'cuenta_correo_id');
    }
}
