<?php

namespace Modules\Shared\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Rol extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'roles';

    protected $fillable = ['nombre', 'estado', 'es_bloqueo', 'created_by', 'updated_by'];

    /**
     * Whether the role means "NO ACCESS" instead of a kind of user.
     *
     * The per-app menu offers it to remove an app from the reach of
     * someone who would inherit it (a commercial reaches the apps of the
     * entity he is linked to, and not all of them are his).
     */
    public function esBloqueo(): bool
    {
        return (bool) $this->es_bloqueo;
    }

    /**
     * The slug of the app the role manages, or null.
     *
     * The role that manages an APP (the psychologist leader of the BRP
     * assistance): its scope is the whole client list of that app, not the
     * entities someone assigned to it.
     *
     * It travels with the role so the screens can say what the role
     * reaches instead of promising the wrong thing (the form of the user
     * used to say that the assigned entities are what gives it the apps,
     * which is true for a CLIENT and false for this role).
     *
     * @return string|null
     */
    public function getAlcanceAppAttribute(): ?string
    {
        $slug = config('alcance.app_por_rol.'.$this->nombre);

        return is_string($slug) && $slug !== '' ? $slug : null;
    }

    /**
     * The category of the role: 'staff' or 'cliente'.
     *
     * It travels with the role so the screens can tell the two apart
     * without hardcoding names: un CLIENTE solo alcanza las apps de su
     * entidad, y el equipo recibe las suyas una por una en el menu de
     * roles por app.
     *
     * @return string
     */
    public function getCategoriaAttribute(): string
    {
        return config('alcance.categoria_por_rol.'.$this->nombre) === 'cliente'
            ? 'cliente'
            : 'staff';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_merge(parent::toArray(), [
            'alcance_app' => $this->getAlcanceAppAttribute(),
            'categoria' => $this->getCategoriaAttribute(),
            'es_bloqueo' => $this->esBloqueo(),
        ]);
    }
}
