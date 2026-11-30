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
        'copy_hash',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'condicion' => 'array',
        'activo' => 'boolean',
        'orden' => 'integer',
        'espera_dias' => 'integer',
    ];

    /**
     * The fields that ARE the copy.
     */
    private const CAMPOS_COPIA = [
        'asunto',
        'asunto_b',
        'asunto_c',
        'preheader',
        'cuerpo',
        'cta_etiqueta',
        'cta_url',
        'etapa_destino',
    ];

    protected static function booted(): void
    {
        // A copy that a human rewrote is no longer the copy of the seed.
        // The fingerprint is dropped HERE and not in the controller, so the
        // rule holds no matter how the copy was changed (the screen, the
        // console, a script).
        static::updating(function (FrioPaso $paso): void {
            $cambiaLaCopia = false;

            foreach (self::CAMPOS_COPIA as $campo) {
                if ($paso->isDirty($campo)) {
                    $cambiaLaCopia = true;

                    break;
                }
            }

            // The seed writes the fingerprint together with the copy: it
            // is saying "this is the copy of the file". A human does not.
            if ($cambiaLaCopia && ! $paso->isDirty('copy_hash')) {
                $paso->copy_hash = null;
            }
        });
    }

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

    /**
     * The fingerprint of the copy that is stored.
     *
     * It is the fingerprint of the FILE the seed wrote, and NOT the
     * fingerprint of what the step holds: a step that was edited by hand
     * keeps the fingerprint of the seed that created it, and that is
     * exactly how the seed knows that it must not overwrite it.
     */
    public function copyHash(string $contenido): string
    {
        return hash('sha256', $contenido);
    }
}
