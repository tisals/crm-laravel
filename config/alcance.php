<?php

return [

    /*
    |--------------------------------------------------------------------------
    | El alcance de los roles que manejan una APP
    |--------------------------------------------------------------------------
    |
    | Un rol puede estar atado a una app: quien lo tiene ve los CLIENTES de
    | esa app y nada mas. Es lo que necesita la responsable de la asistencia
    | BRP (la psicologa del programa): todas las empresas que tienen
    | Vesta contratada, y no las 8.769 del directorio.
    |
    | El cliente de una marca (el rol "Cliente") es el caso contrario: ve
    | solo la entidad a la que esta vinculado.
    |
    | Sin esta regla, el unico alcance que le tocaba a un rol que no es
    | "Comercial" ni es una marca era NINGUNO: la psicologa habria visto
    | el directorio entero.
    |
    */

    'app_por_rol' => [
        // El rol => el slug de la app (la de apps.slug).
        'Asistencia BRP' => 'vesta',
    ],

];
