<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Importacion de los CSV
    |--------------------------------------------------------------------------
    |
    | Los importadores de CSV (los seeders) tienen dos modos:
    |
    |   - 'reemplazar' (el default): la base se arma desde cero. Es lo que
    |     hace `crm:reset` (migrate:fresh + seed): borra las entidades que
    |     el CSV menciona y las vuelve a crear. Solo tiene sentido en una
    |     base vacia.
    |
    |   - 'actualizar': sobre una base VIVA, cada fila del CSV actualiza la
    |     ficha que ya existe (por el NIT base). No borra nada, no cambia
    |     los ids y no toca el enriquecimiento. Es lo que usa
    |     `crm:actualizar-csv`.
    |
    */

    'csv' => [
        'modo' => env('CRM_CSV_MODO', 'reemplazar'),

        // Solo informa: no escribe nada.
        'dry_run' => filter_var(env('CRM_CSV_DRY_RUN', false), FILTER_VALIDATE_BOOLEAN),

        // De donde se leen los CSV (por defecto, los del repo). Permite
        // apuntar a otro archivo sin tocar codigo.
        'rutas' => [
            'entidades' => env('CRM_CSV_ENTIDADES', database_path('csv/Entidades.csv')),
            'oportunidades' => env('CRM_CSV_OPORTUNIDADES', database_path('csv/oportunidades.csv')),
        ],
    ],

];
