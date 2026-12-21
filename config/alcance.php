<?php

return [

    /*
    |--------------------------------------------------------------------------
    | El alcance de los roles que manejan una APP
    |--------------------------------------------------------------------------
    |
    | Un rol puede estar atado a una app: quien lo tiene ve los CLIENTES de
    | esa app y nada mas. Es lo que necesita la responsable de la asistencia
    | BRP (la psicologa LIDER del programa): todas las empresas que tienen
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
    | Los roles de CARTERA: ven las entidades que les asignaron
    |--------------------------------------------------------------------------
    |
    | Un psicologo (que no es el lider) NO maneja la app: atiende a los
    | clientes que le asignaron y no a todos los de Vesta. Su alcance son
    | las entidades de su vinculo, como el del comercial.
    |
    | El rol "Cliente" tambien es de cartera (la entidad a la que esta
    | vinculado), pero tiene su propio caso porque es el unico que puede
    | vincularse a una entidad sin ser nuestro.
    |
    | Ojo: la entidad que se asigna le da acceso a TODAS las apps de esa
    | entidad. A las marcas de la casa (Deseguridad, Tecnoinnsoft) eso
    | son 15 apps, asi que a un psicologo se le asignan clientes que solo
    | tengan Vesta.
    |
    */

    'cartera_por_rol' => [
        'Psicólogo',
    ],

    /*
    |--------------------------------------------------------------------------
    | El rol que cada APP entiende
    |--------------------------------------------------------------------------
    |
    | Cada app decide con su propio vocabulario si el usuario administra o
    | no: Vesta lee 'admin' o 'lider' de la sesion, no el nombre del rol
    | del CRM ('Psicólogo líder'). El CRM no puede suponerlo, asi que el
    | diccionario vive aqui.
    |
    | La lista de cada app son los roles GLOBALES que esa app entiende como
    | "administrador". El rol que el usuario tiene EN la app (la tabla
    | `usuario_app_rol`) se compara contra esta lista.
    |
    | Lo que la app recibe es el NOMBRE del rol que el usuario tiene en esa
    | app (y el global, si no tiene ninguna asignada).
    |
    */

    'rol_por_app' => [
        'vesta' => [
            // Quién administra Vesta: el super admin, quien administra la
            // app por concesión, y la líder del programa (que ve todas las
            // sesiones de los clientes de Vesta).
            'admin' => ['SuperAdmin', 'Administrador de app', 'Psicólogo líder'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | La CATEGORIA de cada rol: staff o cliente
    |--------------------------------------------------------------------------
    |
    | Hay dos maneras de tener acceso y cada rol usa una:
    |
    |   - 'cliente' (la empresa que contrata una de las apps): sus accesos
    |     se definen a TRAVES DEL TENANT. Alcanza las apps que tiene
    |     contratadas su entidad, como estaba implementado al principio.
    |
    |   - 'staff' (los proveedores, los colaboradores, los psicologos, el
    |     equipo comercial): sus accesos se definen A TRAVES DEL USUARIO.
    |     Alcanza las apps que se le asignaron, una por una, en el menu de
    |     roles por app. Los tenants de sus entidades NO le dan apps: no
    |     todos los usuarios van a llegar a todas las aplicaciones.
    |
    */

    'categoria_por_rol' => [
        'Cliente' => 'cliente',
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
        'Psicólogo',
    ],

];
