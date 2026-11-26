<?php

namespace App\Frio\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A step of the sequence: a wait, a condition, the template and the CTA.
 *
 * The template is DATA. The copy is edited from the review screen (and
 * approved there) without touching the code, because the strategy has to
 * change as the results come in.
 */
class FrioPaso extends Model
{
    use SoftDeletes;

    protected $table = 'frio_paso';

    public const ESTADO_BORRADOR = 'borrador';
    public const ESTADO_APROBADO = 'aprobado';

    public const TIPO_AUTORIZACION = 'autorizacion';
    public const TIPO_COMERCIAL = 'comercial';

    protected $fillable = [
        'campania_id',
        'orden',
        'tipo',
        'espera_dias',
        'condicion',
        'asunto',
        'asunto_b',
        'asunto_c',
        'preheader',
        'cuerpo',
        'cta_etiqueta',
        'cta_url',
        'etapa_destino',
        'estado',
        'activo',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'condicion' => 'array',
        'activo' => 'boolean',
        'orden' => 'integer',
        'espera_dias' => 'integer',
    ];

    public function campania()
    {
        return $this->belongsTo(FrioCampania::class, 'campania_id');
    }

    /**
     * The subject of the step: the A/B variant when the campaign asks for
     * one, the plain subject otherwise.
     */
    public function asuntoPara(?string $variante = null): string
    {
        if ($variante === 'b' && filled($this->asunto_b)) {
            return $this->asunto_b;
        }

        if ($variante === 'c' && filled($this->asunto_c)) {
            return $this->asunto_c;
        }

        return $this->asunto;
    }

    /**
     * Whether the step is ready to go out.
     */
    public function estaAprobado(): bool
    {
        return $this->estado === self::ESTADO_APROBADO;
    }
}
