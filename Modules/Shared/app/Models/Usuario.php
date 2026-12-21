<?php

namespace Modules\Shared\Models;

use App\Models\Entidad;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class Usuario extends Authenticatable
{
    use HasApiTokens, HasFactory, SoftDeletes;

    protected $table = 'usuarios';

    protected $fillable = [
        'nombre',
        'email',
        // El telefono, para entrar con el (ver TelefonoNormalizador).
        'telefono',
        'telefono_normalizado',
        'password_hash',
        'rol_id',
        'estado',
        'created_by',
        'updated_by',
        // El segundo factor por correo.
        'two_factor_enabled',
        'two_factor_email',
    ];

    protected $hidden = [
        'password_hash',
    ];

    protected function casts(): array
    {
        return [
            'password_hash' => 'hashed',
            'two_factor_enabled' => 'boolean',
        ];
    }

    public function getAuthPassword(): string
    {
        return $this->password_hash;
    }

    /** Scope: solo usuarios con rol de super_admin (rol_id=1) */
    public function scopeAdmins(Builder $query): Builder
    {
        return $query->where('rol_id', 1)->where('estado', 'Activo');
    }

    public function rol(): BelongsTo
    {
        return $this->belongsTo(Rol::class, 'rol_id');
    }

    public function entidades(): BelongsToMany
    {
        // Entidad will be in a different module or shared? We can reference it dynamically or via standard namespace
        return $this->belongsToMany(Entidad::class, 'entidad_usuario', 'usuario_id', 'entidad_id')
            ->withTimestamps();
    }
}
