<?php

namespace App\Frio\Services;

/**
 * The copy of the tecnoinnsoft.com cold campaign.
 *
 * It is DATA, not code: the copy is edited and approved from the review
 * screen, because the strategy has to change as the results come in.
 *
 * The sequence is the cold one (the "tramo 1"): its only goal is to get the
 * company to register for the digital diagnostic, and the reason is to
 * improve its minimum standards (SG-SST). From the registration, the
 * WordPress funnel takes over.
 *
 * The cadence is explicit, step by step: day 0 (the permission), day 2,
 * day 5, day 7 and day 9.
 */
class CopiaCampanaTis
{
    /**
     * The steps of the campaign.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function pasos(): array
    {
        return [
            [
                'orden' => 1,
                'tipo' => 'autorizacion',
                'espera_dias' => 0,
                'condicion' => ['solo_tipo' => 'persona_natural'],
                'asunto' => 'Su autoevaluacion SG-SST y un permiso que le pido',
                'asunto_b' => 'Le escribo de parte de tecnoinnsoft.com: informacion y un permiso',
                'preheader' => 'Le cuento que es el diagnostico digital y le pido permiso para seguirle escribiendo.',
                'cuerpo' => <<<'TXT'
Cordial saludo, {{nombre}}:

Le escribo por un motivo concreto y, antes de todo, para pedirle permiso.

Al revisar el registro publico de autoevaluaciones de los estandares minimos (SG-SST) del Ministerio de Trabajo aparece {{empresa}}, con una calificacion de {{calificacion}} ({{banda}}). No es una sancion: es lo que su propia empresa respondio en la autoevaluacion de los estandares que le aplican.

Usted ya sabe lo que significa ese numero: hay una parte de la gestion que todavia no esta documentada ni medida como debería. Y en la mayoria de las empresas, esa parte no es la maquinaria ni la obra. Es la forma en que la informacion se registra, se revisa y se toman decisiones.

Desde {{SENDER_NAME}} ({{SENDER_TITLE}}) hacemos un diagnostico digital de esa gestion: cuanto de su operacion ya esta en papel, cuanto esta en un sistema y cuanto se puede defender con evidencia. No le voy a vender nada. Le devuelvo una foto de su propia gestion, con la misma honestidad con la que el SG-SST evalua los estandares.

Antes de seguir, dos cosas:

1) Me autoriza a enviarle informacion sobre el diagnostico digital?
   SI, PUEDEN ESCRIBIRME: {{AUTORIZAR_LINK}}

2) Prefiere que no le escribamos mas? Con un clic no le escribimos nunca mas:
   NO, POR FAVOR, NO ESCRIBANME: {{UNSUBSCRIBE_LINK}}

Cualquiera de las dos respuestas esta bien. Si no contesta, no le volvemos a escribir.

Un cordial saludo,

{{SENDER_NAME}}
{{SENDER_TITLE}}
{{empresa}}

--
Este mensaje se envia a {{nombre}} ({{email}}) porque {{empresa}} aparece en el registro publico de autoevaluacion de estandares minimos SG-SST del Ministerio de Trabajo. {{empresa}} trata sus datos personales para enviarle este mensaje y, si usted lo autoriza, comunicaciones sobre el diagnostico digital. El diagnostico es gratuito y al registrarse en {{DIAGNOSTICO_LINK}} queda registrado su consentimiento. Puede pedir la supresion de sus datos en cualquier momento con el enlace de baja o respondiendo este correo con la palabra BAJA.
TXT,
                'cta_etiqueta' => 'Si, pueden escribirme',
                'cta_url' => '{{AUTORIZAR_LINK}}',
                'etapa_destino' => 'Enviado',
            ],
            [
                'orden' => 2,
                'tipo' => 'comercial',
                'espera_dias' => 2,
                'condicion' => ['requiere_autorizacion_resuelta' => true],
                'asunto' => 'El {{calificacion}}% de su autoevaluacion y la renovacion que se le podia caer',
                'asunto_b' => 'Sabe cuanto de su gestion SST esta en papel y cuanto en un sistema?',
                'asunto_c' => '{{empresa}} obtuvo {{calificacion}}% en su autoevaluacion. Ese no es el numero que le va a preguntar su cliente.',
                'preheader' => 'La historia de una empresa que casi pierde una renovacion por no poder demostrar su gestion.',
                'cuerpo' => <<<'TXT'
Cordial saludo, {{nombre}}:

Hace poco revisamos el caso de una PyME de servicios con 35 trabajadores. Estaba a punto de perder la renovacion de un contrato con un cliente estrategico. La razon: su autoevaluacion de estandares minimos dio {{calificacion}}% y el cliente pidio ver la calificacion antes de renovar.

La primera reunion fue tensa. La respuesta fue "si tenemos SG-SST", pero no habia como demostrarlo en cifras. La segunda reunion, con la calificacion sobre la mesa, estuvo a punto de ser la ultima.

No le escribo para venderle algo. Le escribo porque su empresa ya tiene el dato publico: {{calificacion}}% en su autoevaluacion, {{semaforo}}. Y porque existe una forma de tomar ese dato y convertirlo en gestion defendible: el diagnostico digital.

Que es, en una frase: el mismo ejercicio del SG-SST (planear, hacer, verificar, actuar) pero sobre su operacion digital real. Que de su informacion quedo registrada, que de su informacion se puede auditar, y que parte de su gestion hoy depende de una persona que se acuerda de un numero.

Este es el enlace para resolverlo en 20 minutos: {{DIAGNOSTICO_LINK}}

Y si quiere ver primero el detalle publico de su propia autoevaluacion, aqui esta: {{diagnostico_url}}

Un cordial saludo,

{{SENDER_NAME}}
{{SENDER_TITLE}}

--
Puede darse de baja de estos mensajes con este enlace: {{UNSUBSCRIBE_LINK}} | Remitente: {{remitente_email}}
TXT,
                'cta_etiqueta' => 'Hacer el diagnostico',
                'cta_url' => '{{DIAGNOSTICO_LINK}}',
                'etapa_destino' => 'Enviado',
            ],
            [
                'orden' => 3,
                'tipo' => 'comercial',
                'espera_dias' => 5,
                'condicion' => [],
                'asunto' => 'El estandar que le esta fallando (y no es el de los trabajadores)',
                'asunto_b' => 'La diferencia entre "tenemos SG-SST" y "podemos demostrarlo"',
                'preheader' => 'Lo que la autoevaluacion no dice, y por eso casi nadie lo mira.',
                'cuerpo' => <<<'TXT'
Cordial saludo, {{nombre}}:

Hay algo curioso en la autoevaluacion de estandares minimos: casi todas las empresas reprueban por el mismo lado, y no es el que uno imagina.

No reprueban por tener pocos trabajadores en obra ni por la parte tecnica. Reprueban por la zona que nadie mira: la informacion. El registro de las decisiones, la evidencia de las reuniones, la trazabilidad de las disposiciones correctivas, el historico de lo que se hizo cuando algo salio mal.

Es la zona que el SG-SST evalua con una pregunta simple: si manana hay una inspeccion, usted puede mostrar la evidencia? Y cuando esa respuesta es no, la empresa no esta en problemas por lo que hizo: esta en problemas por lo que no puede demostrar.

Su autoevaluacion publico esta aqui: {{diagnostico_url}} ({{calificacion}}%, {{semaforo}}).

El diagnostico digital revisa justo esa zona, en su propia operacion, y le entrega un mapa de lo que ya esta resuelto y de lo que todavia depende de la memoria de alguien.

El enlace: {{DIAGNOSTICO_LINK}}

Un cordial saludo,

{{SENDER_NAME}}
{{SENDER_TITLE}}

--
Puede darse de baja de estos mensajes con este enlace: {{UNSUBSCRIBE_LINK}} | Remitente: {{remitente_email}}
TXT,
                'cta_etiqueta' => 'Ver el diagnostico',
                'cta_url' => '{{DIAGNOSTICO_LINK}}',
                'etapa_destino' => 'Enviado',
            ],
            [
                'orden' => 4,
                'tipo' => 'comercial',
                'espera_dias' => 7,
                'condicion' => [],
                'asunto' => 'Planear, hacer, verificar, actuar: los mismos cuatro pasos, pero en digital',
                'asunto_b' => 'Lo que va a ver en el diagnostico (son 20 minutos)',
                'preheader' => 'Le cuento exactamente lo que entrega el diagnostico, para que decida si le sirve.',
                'cuerpo' => <<<'TXT'
Cordial saludo, {{nombre}}:

Para que decida con informacion y no con una promesa, le cuento exactamente lo que entrega el diagnostico.

El diagnostico recorre los mismos cuatro pasos que evalua el SG-SST, pero aplicados a su gestion digital:

1) PLANEAR. Que hay de su gestion documentado: politicas, procedimientos, matrices, planes. Y que esta en la cabeza de alguien.

2) HACER. Como se ejecuta y como queda registro de lo ejecutado. Si el registro existe, la empresa puede mostrar lo que hizo.

3) VERIFICAR. Que se revisa, con que frecuencia y con que evidencia. Aqui es donde una empresa que "tiene SG-SST" se diferencia de una que puede probarlo.

4) ACTUAR. Que se hizo con lo que se encontro, y si quedo evidencia del cierre. Es la diferencia entre corregir un hallazgo y archivarlo.

El resultado es un mapa: que parte de su gestion ya esta defendible, que parte no, y por donde empezar a cambiarlo. Sin software, sin instalar nada, sin cambiar su forma de trabajar. Primero el mapa, y despues decide usted si hace algo con el.

Link: {{DIAGNOSTICO_LINK}}

El diagnostico es gratuito y toma unos 20 minutos. Si antes le quedan dudas, puede escribirnos a {{remitente_email}} y le respondemos.
Un cordial saludo,

{{SENDER_NAME}}
{{SENDER_TITLE}}

--
Puede darse de baja de estos mensajes con este enlace: {{UNSUBSCRIBE_LINK}} | Remitente: {{remitente_email}}
TXT,
                'cta_etiqueta' => 'Agendar 20 minutos',
                'cta_url' => '{{CALENDAR_LINK}}',
                'etapa_destino' => 'Enviado',
            ],
            [
                'orden' => 5,
                'tipo' => 'comercial',
                'espera_dias' => 9,
                'condicion' => [],
                'asunto' => 'Cierro el tema: si no es ahora, no insisto mas',
                'asunto_b' => 'Ultimo mensaje mio (y con la opcion de que no le escriba mas)',
                'preheader' => 'Ultimo correo de esta serie. Con la opcion de dejar de recibirlos.',
                'cuerpo' => <<<'TXT'
Cordial saludo, {{nombre}}:

Este es el ultimo correo de esta serie y quiero que sea claro por que.

Le escribi {{envios_total}} veces porque su autoevaluacion publica ({{calificacion}}%, {{semaforo}}) dice que hay margen de mejora, y porque ese margen, en su caso, es concreto. Si hoy no es el momento, esta perfecto: la informacion sigue publica y el enlace sigue funcionando.

Si quiere intentarlo, aqui esta el diagnostico: {{DIAGNOSTICO_LINK}}

Y si prefers que no le escriba nunca mas, un clic y se acaba: {{UNSUBSCRIBE_LINK}}

Gracias por leerlo y por su tiempo.

{{SENDER_NAME}}
{{SENDER_TITLE}}
{{empresa}}

--
Este mensaje se envia a {{nombre}} ({{email}}). Puede pedir la supresion de sus datos con el enlace de baja o respondiendo con la palabra BAJA. Remitente: {{remitente_email}}
TXT,
                'cta_etiqueta' => 'Ver el diagnostico',
                'cta_url' => '{{DIAGNOSTICO_LINK}}',
                'etapa_destino' => 'Enviado',
            ],
        ];
    }

    /**
     * The stages of the tecnoinnsoft campaign's pipeline.
     *
     * @return array<int, string>
     */
    public static function etapas(): array
    {
        return [
            'Listo para enviar',
            'Enviado',
            'Se registro al diagnostico',
            'Diagnostico completado',
            'Plan entregado',
            'Discovery reservado',
            'Discovery realizado',
            'Consultoria ofrecida',
            'Consultoria cerrada',
            'Descartada',
        ];
    }
}
