<?php

return [

    /*
    |---------------------------------------------------------------------------
    | GUARDA DE BASE DE DATOS
    |---------------------------------------------------------------------------
    |
    | `minerva` es la base de PRODUCCIÓN (mientras no haya VPS). Un
    | `migrate:fresh` contra ella borra el trabajo de todos: empresas con su
    | NIT, sus contactos, sus oportunidades, la campaña y los permisos.
    |
    | Esta guarda hace que los comandos que DESTRUYAN datos solo corran
    | contra una base de pruebas. No es un candado perfecto (si la app se
    | conecta como root, el permiso no alcanza): es la segunda capa, la
    | primera es el usuario de base de datos SIN privilegio de DROP.
    |
    */

    'enabled' => env('DB_GUARD_ENABLED', true),

    /*
    | Los comandos que pueden borrar lo que hay. `db:seed` NO va acá: el
    | entrypoint lo corre en cada arranque y el deploy lo corre con
    | `--class=PermisoSeeder`.
    */
    'blocked_commands' => [
        'migrate:fresh',
        'migrate:reset',
        'migrate:rollback',
        'db:wipe',
    ],

    /*
    | Las bases donde esos comandos SÍ se permiten: las de pruebas.
    | El patrón acepta * y ?.
    */
    'test_database_patterns' => [
        '*_testing*',
        '*_test*',
        '*_scratch*',
        '*_tmp*',
        'crm_testing*',
    ],

    /*
    | Las bases de producción: nunca, aunque el nombre parezca de pruebas.
    | Acepta patrones (* y ?).
    */
    'production_databases' => [
        'minerva*',
        'deseguridad*',
        'documentacion_sst*',
    ],

    /*
    | La puerta de salida: con esta variable los comandos destructivos
    | corren igual (y queda registrado en el log). Es para el que SABE
    | lo que hace.
    */
    'escape_hatch' => 'ALLOW_DESTRUCTIVE_DB_OPS',

];
