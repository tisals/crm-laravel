<?php

namespace Database\Seeders;

use App\Models\Etiqueta;
use Illuminate\Database\Seeder;

/**
 * Las etiquetas con las que se segmenta la base de las campanas en frio.
 *
 * El correo pide UNA palabra: a que area le quita mas tiempo a la semana.
 * La respuesta llega al buzon manual y se coloca a mano; estas son las
 * palabras que puede poner, para que el dueno no tenga que inventar la
 * etiqueta cada vez (y para que el filtro de la pantalla las encuentre
 * siempre con el mismo nombre).
 *
 * Se siembran solas y de a prueba de repeticiones: se crean las que
 * falten y no se tocan las que ya estan (pueden tener estado, nombre
 * editado o estar en uso).
 */
class EtiquetasInicialesSeeder extends Seeder
{
    /**
     * Las cuatro areas que pregunta el primer correo de la campana.
     *
     * @var array<int, string>
     */
    private const AREAS = [
        'Captar',
        'Contestar',
        'Seguimiento',
        'Presupuestos',
    ];

    public function run(): void
    {
        foreach (self::AREAS as $nombre) {
            Etiqueta::firstOrCreate(
                ['nombre' => $nombre],
                ['estado' => 'Activo'],
            );
        }
    }
}
