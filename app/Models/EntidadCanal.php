<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * `complementar-entidad` — a contact channel of an entity.
 *
 * A company is reached in several ways and each way may repeat: a phone, a
 * mobile, an email, its website, its social networks, its address. `entidad`
 * carries ONE value per kind; this table carries the whole list, typed, so
 * the front can show every channel without guessing what it is.
 *
 * @property int $id
 * @property int $entidad_id
 * @property string $tipo
 * @property string $valor
 * @property string|null $etiqueta
 * @property bool $es_principal
 * @property string|null $fuente
 * @property string $estado
 */
class EntidadCanal extends Model
{
    use SoftDeletes;

    /**
     * The kinds of channel the CRM knows about.
     *
     * @var array<int, string>
     */
    public const TIPOS = [
        'telefono',
        'movil',
        'email',
        'web',
        'facebook',
        'instagram',
        'linkedin',
        'twitter',
        'tiktok',
        'youtube',
        'whatsapp',
        'direccion',
        'rut',
        'otro',
    ];

    protected $table = 'entidad_canal';

    protected $fillable = [
        'entidad_id',
        'tipo',
        'valor',
        'etiqueta',
        'es_principal',
        'fuente',
        'estado',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'es_principal' => 'boolean',
    ];

    /**
     * The social network a URL belongs to.
     *
     * The CRM stores one social URL per entity without saying which network
     * it is; the host of the URL says it. The URLs come without a scheme
     * ("instagram.com/frigonovillo"), so one is added before parsing.
     */
    public static function tipoDesdeUrl(string $url): string
    {
        $url = trim($url);

        if ($url === '') {
            return 'web';
        }

        if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $url) !== 1) {
            $url = '//' . ltrim($url, '/');
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($host === '') {
            return 'web';
        }

        $host = preg_replace('/^www\./', '', $host) ?? $host;

        foreach ([
            'facebook' => 'facebook',
            'fb' => 'facebook',
            'instagram' => 'instagram',
            'linkedin' => 'linkedin',
            'twitter' => 'twitter',
            'tiktok' => 'tiktok',
            'youtube' => 'youtube',
            'whatsapp' => 'whatsapp',
        ] as $needle => $tipo) {
            if (str_contains($host, $needle)) {
                return $tipo;
            }
        }

        return 'web';
    }

    /**
     * The entity this channel belongs to.
     */
    public function entidad(): BelongsTo
    {
        return $this->belongsTo(Entidad::class, 'entidad_id');
    }
}
