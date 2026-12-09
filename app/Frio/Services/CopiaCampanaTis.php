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
 *
 * THE SHAPE OF THE SEQUENCE (the rule the five messages follow):
 *
 *   1. Every message ends with an OPEN LOOP: it promises something that
 *      only the next message delivers. That promise is the reason the
 *      recipient opens the next email instead of archiving this one.
 *   2. The FIRST message says out loud how many messages there are and
 *      how often they arrive. A cold series that does not announce its
 *      own length is a series nobody waits for.
 *   3. Every message delivers ONE idea and hands the reader over to the
 *      next one.
 *   4. The last message closes the SERIES, not the door: it says plainly
 *      that it is the last one (the previous message promised it) and
 *      then offers the bulletin, where the person decides whether to keep
 *      receiving what we publish. Nobody is put on a list without
 *      clicking: the click is the authorization the footer talks about.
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
                'asunto' => '¿Ganar por suerte es posible?',
                'asunto_b' => 'Un caso real: una empresa de herrajes',
                'preheader' => 'Correo informativo de bienvenida con opción de no recibir.',
                'cuerpo' => <<<'TXT'
Cordial saludo, {{nombre}}:

{{SENDER_NAME}} le escribe. Voy directo al punto, porque el tema es corto.

Y lo cuento con un caso, porque creo que le va a sonar.

Cuando una empresa grande le abre la puerta a un proveedor, lo primero que pide no es una reunión ni una cotización. Pide información: la de SST, la de calidad, la financiera, la de ventas. Y ahí se decide todo. No gana el que hace mejor el trabajo. Gana el que puede demostrarlo, esa es la suerte cuando la oportunidad y la preparación se encuentran.

No es una teoría. Una empresa de herrajes perdió un contrato así: tenía el trabajo bien hecho y no pudo entregar los papeles cuando se los pidieron.

Por eso hacemos el diagnóstico digital. En 20 minutos le dice qué de su gestión ya se puede demostrar y qué todavía depende de la memoria de alguien. Con eso ordenado, la empresa gana tres cosas:
- Responde más rápido cuando le piden algo. Y el que responde primero, vende primero.
- Deja de gastar horas buscando papeles, versiones y actas que no aparecen.
- Decide con datos, no con la intuición del que se acuerda.

El diagnóstico es gratis y el resultado es suyo. No le vendo nada.

Le escribo cinco veces, una cada dos o tres días. Las cinco giran alrededor de lo mismo: una oportunidad que llegó, y una información que no estaba lista. La próxima le cuenta el caso completo, de principio a fin.

En dos días le escribo con el caso completo. Si prefiere que no le escriba más, deme de baja con un clic y no le escribo nunca más:

Des-suscribirme: {{UNSUBSCRIBE_LINK}}

Y si quiere el caso completo ahora, con un clic me lo pide:

SÍ, QUIERO LEERLO: {{AUTORIZAR_LINK}}

Un cordial saludo,

{{SENDER_NAME}}

--
Este mensaje se envía a {{nombre}} ({{email}}) porque {{empresa}} aparece en el registro público de autoevaluación de estándares mínimos SG-SST del Ministerio de Trabajo o se registro a alguna de nuestras listas de correo (deseguridad.net o Tecnoinnsoft.com). Tecnoinnsoft trata sus datos personales para enviarle este mensaje y, si usted lo autoriza, comunicaciones sobre el diagnóstico digital. El diagnóstico es gratuito y al registrarse en {{DIAGNOSTICO_LINK}} queda registrado su consentimiento. Puede pedir la supresión de sus datos en cualquier momento con el enlace de baja o respondiendo con la palabra BAJA. Remitente: {{remitente_email}}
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
                'asunto' => 'Lo que le pidieron a la empresa de herrajes (y no pudo entregar)',
                'asunto_b' => 'No fue la evaluación: fue no tener la información cuando la pidieron',
                'asunto_c' => 'La oportunidad no se perdió por el resultado. Se perdió por lo que no pudo mostrar.',
                'preheader' => 'Lo que le pidieron a la empresa de herrajes cuando llegó la oportunidad.',
                'cuerpo' => <<<'TXT'
Cordial saludo, {{nombre}}:

Le cuento un caso que se repite, porque explica mejor que cualquier argumento de qué hablamos.

Una empresa de herrajes llevaba años presentando su autoevaluación de estándares mínimos con un resultado que no la dejaba tranquila. Lo veía, lo comentaba y seguía. No creía que hubiera consecuencias reales: nadie la había llamado, nadie la había sancionado.

Un día apareció la oportunidad: una empresa grande le abrió la puerta para ser proveedor. El primer paso no fue una reunión ni una cotización. Fue un pedido de información.

Documentación de SST. Certificados de calidad. Estados financieros. Historial de ventas. Y no tenía cómo entregarlo ordenado, ni en SST ni en lo demás. Lo que existía estaba disperso, incompleto o en la cabeza de alguien.

La oportunidad se perdió. Y lo importante no es que perdiera el negocio: es que la causa no fue la evaluación. Fue no tener la información cuando la pidieron.

Eso es exactamente lo que mide el diagnóstico digital, y toma unos 20 minutos: {{DIAGNOSTICO_LINK}}

Un cordial saludo,

{{SENDER_NAME}}

PS. En el próximo correo le cuento por qué cuatro áreas distintas (SST, calidad, la financiera y las ventas) fallan siempre por la misma causa. Todavía no se la digo.

--
Puede darse de baja de estos mensajes con este enlace: {{UNSUBSCRIBE_LINK}}

Este mensaje se envía a {{nombre}} ({{email}}) porque {{empresa}} aparece en el registro público de autoevaluación de estándares mínimos SG-SST del Ministerio de Trabajo o se registro a alguna de nuestras listas de correo (deseguridad.net o Tecnoinnsoft.com). Tecnoinnsoft trata sus datos personales para enviarle este mensaje y, si usted lo autoriza, comunicaciones sobre el diagnóstico digital. El diagnóstico es gratuito y al registrarse en {{DIAGNOSTICO_LINK}} queda registrado su consentimiento. Puede pedir la supresión de sus datos en cualquier momento con el enlace de baja o respondiendo con la palabra BAJA. Remitente: {{remitente_email}}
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
                'asunto' => 'SST, calidad, financiera, ventas: la misma raíz',
                'asunto_b' => 'El problema casi nunca es el área. Es la información.',
                'preheader' => 'Por qué cuatro áreas distintas fallan por la misma razón.',
                'cuerpo' => <<<'TXT'
Cordial saludo, {{nombre}}:

Hay algo que se repite en las empresas que pierden una oportunidad grande, y no es lo que uno imagina.

No fallan por la parte técnica. No fallan por falta de trabajo ni por falta de clientes. Fallan por la misma zona, cuatro veces: la información.

En SST: el registro de las decisiones, la evidencia de las reuniones, la trazabilidad de lo que se corrigió.
En calidad: los procedimientos que existen, pero que nadie encuentra cuando los piden.
En lo financiero: los números que están, pero no en el formato que el otro necesita.
En ventas: el historial que se recuerda de memoria y no se puede mostrar.

Cuatro áreas, una sola causa: la información no está registrada de una forma que se pueda entregar.

Hay una definición de suerte que sirve aquí: la suerte es el momento en que la oportunidad se encuentra con la preparación. La oportunidad llega sola. La preparación, en este caso, es tener la información lista para mostrar.

Cuando llega la oportunidad, la pregunta no es "¿tiene SG-SST?" ni "¿tiene calidad?". La pregunta es si puede mostrarlo hoy, en el formato en que se lo están pidiendo. Si la respuesta es no, la oportunidad se va con otro.

El diagnóstico digital revisa justo eso, en su propia operación: qué está registrado, qué se puede demostrar y qué depende todavía de la memoria de alguien.

Si quiere ver el mapa de su empresa: {{DIAGNOSTICO_LINK}}

Un cordial saludo,

{{SENDER_NAME}}

PS. En dos días le cuento exactamente qué va a ver cuando haga el diagnóstico, paso por paso. Y le aviso: son veinte minutos, no una hora.

--
Puede darse de baja de estos mensajes con este enlace: {{UNSUBSCRIBE_LINK}}

Este mensaje se envía a {{nombre}} ({{email}}) porque {{empresa}} aparece en el registro público de autoevaluación de estándares mínimos SG-SST del Ministerio de Trabajo o se registro a alguna de nuestras listas de correo (deseguridad.net o Tecnoinnsoft.com). Tecnoinnsoft trata sus datos personales para enviarle este mensaje y, si usted lo autoriza, comunicaciones sobre el diagnóstico digital. El diagnóstico es gratuito y al registrarse en {{DIAGNOSTICO_LINK}} queda registrado su consentimiento. Puede pedir la supresión de sus datos en cualquier momento con el enlace de baja o respondiendo con la palabra BAJA. Remitente: {{remitente_email}}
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
                'asunto_b' => 'Lo que va a ver en el diagnóstico (son 20 minutos)',
                'preheader' => 'Le cuento exactamente lo que entrega el diagnóstico, para que decida si le sirve.',
                'cuerpo' => <<<'TXT'
Cordial saludo, {{nombre}}:

Para que decida con información y no con una promesa, le cuento exactamente lo que entrega el diagnóstico.

El diagnóstico recorre los mismos cuatro pasos que evalúa el SG-SST, pero aplicados a su gestión digital:

1) PLANEAR. Qué hay de su gestión documentado: políticas, procedimientos, matrices, planes. Y qué está en la cabeza de alguien.

2) HACER. Cómo se ejecuta y cómo queda registro de lo ejecutado. Si el registro existe, la empresa puede mostrar lo que hizo.

3) VERIFICAR. Qué se revisa, con qué frecuencia y con qué evidencia. Aquí es donde una empresa que "tiene SG-SST" se diferencia de una que puede probarlo.

4) ACTUAR. Qué se hizo con lo que se encontró, y si quedó evidencia del cierre. Es la diferencia entre corregir un hallazgo y archivarlo.

El resultado es un mapa: qué parte de su gestión ya está defendible, qué parte no, y por dónde empezar a cambiarlo. Sin software, sin instalar nada, sin cambiar su forma de trabajar. Primero el mapa, y después decide usted si hace algo con él.

Si quiere ver el mapa de su empresa: {{DIAGNOSTICO_LINK}}

El diagnóstico es gratis y toma unos 20 minutos. Si antes le quedan dudas, puede escribirnos a {{remitente_email}} y le respondemos.

Un cordial saludo,

{{SENDER_NAME}}

PS. Le queda un correo y es el último de esta serie. Pero cerrar la serie no es cerrar la puerta: al final le cuento cómo seguimos en contacto sin molestarle.

--
Puede darse de baja de estos mensajes con este enlace: {{UNSUBSCRIBE_LINK}}

Este mensaje se envía a {{nombre}} ({{email}}) porque {{empresa}} aparece en el registro público de autoevaluación de estándares mínimos SG-SST del Ministerio de Trabajo o se registro a alguna de nuestras listas de correo (deseguridad.net o Tecnoinnsoft.com). Tecnoinnsoft trata sus datos personales para enviarle este mensaje y, si usted lo autoriza, comunicaciones sobre el diagnóstico digital. El diagnóstico es gratuito y al registrarse en {{DIAGNOSTICO_LINK}} queda registrado su consentimiento. Puede pedir la supresión de sus datos en cualquier momento con el enlace de baja o respondiendo con la palabra BAJA. Remitente: {{remitente_email}}
TXT,
                'cta_etiqueta' => 'Hacer el diagnostico',
                'cta_url' => '{{DIAGNOSTICO_LINK}}',
                'etapa_destino' => 'Enviado',
            ],
            [
                'orden' => 5,
                'tipo' => 'comercial',
                'espera_dias' => 9,
                'condicion' => [],
                'asunto' => 'Se acaba la serie, no la puerta',
                'asunto_b' => 'Esto no es una despedida: el diagnóstico sigue disponible',
                'preheader' => 'El último correo de esta serie. Con el boletín para seguir en contacto y el diagnóstico siempre disponible.',
                'cuerpo' => <<<'TXT'
Cordial saludo, {{nombre}}:

Este es el último correo de esta serie, como le prometí en el anterior, así que cumplo. Pero cerrar esta serie no es cerrar la puerta.

Le escribí {{envios_texto}} por una razón: el caso de la empresa de herrajes no es raro. La mayoría de las empresas que pierden una oportunidad grande no la pierden por lo que hacen, sino por no poder demostrarlo cuando se lo piden. Y eso se resuelve antes de que la oportunidad llegue, no después.

El diagnóstico sigue disponible y sigue siendo gratis: {{DIAGNOSTICO_LINK}}

No tiene fecha de vencimiento. Si hoy no es el momento, está bien: el mapa de su gestión se lo podemos preparar el día en que el negocio lo pida. Y si le surge una duda, escríbame a {{remitente_email}} y le respondemos.

Hay además un canal que no es esta serie de correos: publicamos en el blog de Tecnoinnsoft lo que vamos encontrando en las empresas que hacen su autoevaluación de estándares mínimos. Si quiere que le enviemos esas publicaciones, un clic y queda apuntado al boletín:

QUIERO RECIBIR EL BOLETÍN: {{BOLETIN_LINK}}

Y si prefiere que no le escriba nunca más, un clic y se acaba: {{UNSUBSCRIBE_LINK}}

Un cordial saludo,

{{SENDER_NAME}}

--
Este mensaje se envía a {{nombre}} ({{email}}) porque {{empresa}} aparece en el registro público de autoevaluación de estándares mínimos SG-SST del Ministerio de Trabajo o se registro a alguna de nuestras listas de correo (deseguridad.net o Tecnoinnsoft.com). Tecnoinnsoft trata sus datos personales para enviarle este mensaje y, si usted lo autoriza, comunicaciones sobre el diagnóstico digital. El diagnóstico es gratuito y al registrarse en {{DIAGNOSTICO_LINK}} queda registrado su consentimiento. Puede pedir la supresión de sus datos en cualquier momento con el enlace de baja o respondiendo con la palabra BAJA. Remitente: {{remitente_email}}
TXT,
                'cta_etiqueta' => 'Ver lo que publicamos',
                'cta_url' => '{{BOLETIN_LINK}}',
                'etapa_destino' => 'Enviado',
            ],
        ];
    }

    /**
     * The fingerprint of a step's copy.
     *
     * It is what tells "the file changed" from "somebody rewrote this
     * by hand": a step whose fingerprint is the one of the file still
     * holds what the file says, and a step with a different one was
     * touched by a person.
     */
    public static function hashDe(array $datos): string
    {
        return hash('sha256', implode("\n", [
            (string) ($datos['asunto'] ?? ''),
            (string) ($datos['asunto_b'] ?? ''),
            (string) ($datos['asunto_c'] ?? ''),
            (string) ($datos['preheader'] ?? ''),
            (string) ($datos['cuerpo'] ?? ''),
            (string) ($datos['cta_etiqueta'] ?? ''),
            (string) ($datos['cta_url'] ?? ''),
        ]));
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
