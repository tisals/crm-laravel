{{--
    La respuesta a la persona que hizo clic.

    El endpoint de tracking le contesta JSON al sitio (que reporta el clic)
    y esto a la persona: alguien que acaba de pulsar "dejar de recibir estos
    mensajes" tiene que ver una confirmacion, no un JSON.

    Los textos van en el idioma de la persona, sin tildes ni caracteres
    raros: la vista se sirve sin saber de donde viene el visitante.
--}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tecnoinnsoft</title>
    <style>
        body {
            font-family: system-ui, -apple-system, "Segoe UI", sans-serif;
            background: #0f1115;
            color: #e7e9ee;
            display: flex;
            min-height: 100vh;
            align-items: center;
            justify-content: center;
            margin: 0;
            padding: 24px;
        }
        .caja {
            max-width: 34rem;
            text-align: center;
        }
        h1 { font-size: 1.4rem; font-weight: 600; margin: 0 0 12px; }
        p { color: #a6adbd; line-height: 1.6; margin: 0 0 8px; }
        a { color: #7aa2f7; }
    </style>
</head>
<body>
    <div class="caja">
        <h1>{{ $confirmacion }}</h1>
        <p>Si tiene alguna duda, respondanos este correo y le respondemos.</p>
        <p><a href="https://tecnoinnsoft.com">Tecnoinnsoft</a></p>
    </div>
</body>
</html>
