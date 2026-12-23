<?php

namespace Modules\CRM\Models;

use App\Models\Entidad;
use App\Models\Persona;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Contacto extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'contacto';

    protected $fillable = [
        'entidad_id',
        'persona_id',
        'nombres',
        'apellidos',
        'area',
        'cargo',
        'tel_contacto',
        'movil',
        'email_contacto',
        'email_secundario',
        'rol',
        'etapa',
        'estado',
        'score',
        'diagnostico_data',
        'fuente',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'diagnostico_data' => 'array',
        ];
    }

    public function entidad()
    {
        return $this->belongsTo(Entidad::class, 'entidad_id');
    }

    /**
     * The person behind the contact (the person registry).
     */
    public function persona()
    {
        return $this->belongsTo(Persona::class, 'persona_id');
    }

    /**
     * The labels of the contact: the word that answered the campaign
     * (Captar, Contestar, Seguimiento o Presupuestos), placed by hand after
     * reading the reply in the mailbox. They are what lets a campaign
     * segment who said what.
     */
    public function etiquetas()
    {
        return $this->belongsToMany(Etiqueta::class, 'contacto_etiqueta', 'contacto_id', 'etiqueta_id');
    }
}
