<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * The role a user holds in an app.
 *
 * The user has ONE global role in the CRM and, in each app he reaches,
 * the role he holds there: Patricia Moreno is a Comercial in the CRM and
 * the administrator of Vesta. The apps declare which of the roles of the
 * house are their administrators (config/alcance.php).
 */
class UsuarioAppRol extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'usuario_app_rol';

    protected $fillable = [
        'usuario_id',
        'app_id',
        'rol_id',
        'created_by',
    ];

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class, 'app_id');
    }

    public function rol(): BelongsTo
    {
        return $this->belongsTo(Rol::class, 'rol_id');
    }
}
