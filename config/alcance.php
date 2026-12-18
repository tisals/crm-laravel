<?php

return [

    /*
    |--------------------------------------------------------------------------
    | El alcance de los roles que manejan una APP
    |--------------------------------------------------------------------------
    |
    | Un rol puede estar atado a una app: quien lo tiene ve los CLIENTES de
    | esa app y nada mas. Es lo que necesita la responsable de la asistencia
    | BRP (la psicologa lider del programa): todas las empresas que tienen
    | Vesta contratada, y no las 8.769 del directorio.
    |
    | El cliente de una marca (el rol "Cliente") es el caso contrario: ve
    | solo la entidad a la que esta vinculado.
    |
    | Sin esta regla, el unico alcance que le tocaba a un rol que no es
    | "Comercial" ni es una marca era NINGUNO: la psicologa habria visto
    | el directorio entero.
    |
    | La clave del mapa es el nombre EXACTO del rol. Cuando hagan falta mas
    | psicologos (no solo la lider), se agrega la otra fila aqui y el rol
    | nuevo existe con su alcance, sin tocar codigo.
    |
    */

    'app_por_rol' => [
        // El rol => el slug de la app (la de apps.slug).
        'Psicólogo líder' => 'vesta',
    ],

    /*
    |--------------------------------------------------------------------------
    | Los roles que se pueden VINCULAR a una entidad
    |--------------------------------------------------------------------------
    |
    | Quien esta vinculado a una entidad tiene acceso a las apps de esa
    | entidad (es el camino por el que un cliente llega a la app de su
    | marca). La lista se lee desde el endpoint que asigna usuarios a
    | entidades.
    |
    | Los roles que manejan una app (los de "app_por_rol") quedan
    | vinculables SOLOS: el vinculo es lo que le da acceso a la app, y su
    | alcance en el CRM lo da la app entera. Sin esa excepcion, la
    | psicologa lider no se podia vincular a ninguna entidad y no llegaba
    | a Vesta.
    |
    */

    'roles_vinculables' => [
        'Comercial',
        'SuperAdmin',
        'Cliente',
    ],

];
