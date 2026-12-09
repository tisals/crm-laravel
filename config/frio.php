<?php

return [

    /*
    |---------------------------------------------------------------------------
    | La URL publica del tracking
    |---------------------------------------------------------------------------
    |
    | Los links de los correos (la baja, el permiso, el boletin y el pixel de
    | la apertura) apuntan a un endpoint PUBLICO del CRM: el sitio de la
    | marca no tiene esa ruta y por eso los links daban 404 (la campana no
    | midio ni una apertura, ni un clic, ni una baja).
    |
    | La ruta publica es la del tunel de Cloudflare, que llega al CRM por
    | dentro de la red de Docker:
    |
    |   https://mercury.tecnoinnsoft.com/api/v1/frio/tracking
    |
    | Con la regla del tunel:
    |
    |   - hostname: mercury.tecnoinnsoft.com
    |   - path:     /api/v1/frio/tracking/*
    |   - service:  http://minerva-backend:80
    |
    | Si se deja vacio, los links vuelven a la ruta vieja (la del sitio de la
    | marca), que es la que no existe.
    |
    */

    'tracking_base' => env('FRIO_TRACKING_BASE'),

];
