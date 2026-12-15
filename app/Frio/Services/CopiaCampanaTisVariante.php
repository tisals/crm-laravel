<?php

namespace App\Frio\Services;

/**
 * The copy of the tecnoinnsoft.com cold campaign, VARIANT.
 *
 * It is the same sequence (four commercial messages, day 0, 5, 7 and 9) with
 * the copy rewritten with the playbook of direct-response email: sell in
 * every message, provoke an answer instead of pleasing, filter the audience
 * with a clear stance.
 *
 * WHAT CHANGED, AND WHY:
 *
 *   1. TWO VERSIONS OF EVERY SUBJECT. The subject of a step is not one text:
 *      `asunto` (A) goes to the companies in the `critico` band and
 *      `asunto_b` (B) to the rest, so the two versions can be measured
 *      against each other (the open rate is registered by the pixel).
 *   2. A MICRO-INTERACTION IN THE FIRST MESSAGE: one word (Captar,
 *      Contestar, Seguimiento or Presupuestos). The answer also qualifies: it
 *      says which area is the bottleneck.
 *   3. THE OBJECTION OF THE TIME, HEAD ON: the "50 minutes to 3 and a half"
 *      of the case, which is our own number, and the twenty minutes of the
 *      diagnostic.
 *   4. A CONVERSATIONAL FAQ in the third message, with the P.D. at the end.
 *   5. THE LAST MESSAGE attacks the postponement with the REAL cost of
 *      doing nothing.
 *
 * WHAT DID NOT CHANGE (and must not):
 *
 *   - The permission step (order 1, `tipo: autorizacion`): it is the legal
 *     one, not a selling one, and it only goes to natural persons.
 *   - The legal footer: the consent, the unsubscribe link, the word BAJA and
 *     the permission link.
 *   - The data: only ours (the public registry of minimum standards and the
 *     herrajes case). The third-party statistic of the playbook is NOT
 *     cited: there is no citable source for it.
 *   - The scarcity: there is none. The diagnostic is free and without an
 *     appointment, so the urgency is the cost of postponing, not "the last
 *     places".
 *
 * The canonical copy of the campaign is the one in the database (it is
 * approved on the review screen); this file is what the seed writes.
 */
class CopiaCampanaTisVariante
{
    /**
     * The steps of the campaign: the permission one (unchanged) and the four
     * commercial ones with the variant copy.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function pasos(): array
    {
        $original = CopiaCampanaTis::pasos();

        // The permission step: it is not selling, it is asking, and it does
        // not change.
        $permiso = $original[0];

        return array_merge([$permiso], [
            [
                'orden' => 2,
                'tipo' => 'comercial',
                'espera_dias' => 0,
                'condicion' => [],
                'asunto' => 'La oportunidad se perdió. Y no fue por el precio.',
                'asunto_b' => 'Una palabra y le digo si le conviene',
                'asunto_c' => 'La información llega antes que la oportunidad',
                'preheader' => 'El motivo por el que se va la oportunidad no suele ser el que uno cree.',
                'cuerpo' => <<<'TXT'
Cordial saludo, {{nombre}}:

Le cuento un caso, porque explica mejor que cualquier argumento de qué hablamos.

Una empresa de herrajes llevaba años presentando su autoevaluación de estándares mínimos con un resultado que no la dejaba tranquila. Lo veía, lo comentaba y seguía. No creía que hubiera consecuencias reales: nadie la había llamado, nadie la había sancionado.

Un día apareció la oportunidad: una empresa grande le abrió la puerta para ser proveedor. El primer paso no fue una reunión ni una cotización. Fue un pedido de información.

Documentación de SST. Certificados de calidad. Estados financieros. Historial de ventas. Y no tenía cómo entregarlo ordenado. Lo que existía estaba disperso, incompleto o en la cabeza de alguien.

La oportunidad se perdió. Y lo importante no es que perdiera el negocio: es que la causa no fue la evaluación, ni el precio, ni el mercado. Fue no tener la información cuando la piden.

Es un caso más común de lo que parece: casi siempre se pierde la oportunidad por lo que no se puede demostrar, no por lo que se hace mal.

Como esto no se arregla con una llamada de cuarenta minutos, le hago una pregunta de una palabra: ¿cuál de estas áreas le quita más tiempo a la semana: Captar, Contestar, Seguimiento o Presupuestos?

Con una palabra le digo si el diagnóstico digital de {{SENDER_NAME}} le sirve o no. Si me dice que ninguna, también es una respuesta válida: se lo agradezco y no le escribo más.

Responda con una sola palabra y le contesto: {{CONTESTAR_LINK}}

Un cordial saludo,

{{SENDER_NAME}}

PS. En el próximo correo le cuento por qué cuatro áreas distintas (SST, calidad, la financiera y las ventas) fallan siempre por la misma causa. Todavía no se la digo.

--
Puede darse de baja de estos mensajes con este enlace: {{UNSUBSCRIBE_LINK}}

Este mensaje se envía a {{nombre}} ({{email}}) porque {{empresa}} aparece en el registro público de autoevaluación de estándares mínimos SG-SST del Ministerio de Trabajo o se registro a alguna de nuestras listas de correo (deseguridad.net o Tecnoinnsoft.com). Tecnoinnsoft trata sus datos personales para enviarle este mensaje y, si usted lo autoriza, comunicaciones sobre el diagnóstico digital. El diagnóstico es gratuito y al registrarse en {{DIAGNOSTICO_LINK}} queda registrado su consentimiento. Puede pedir la supresión de sus datos en cualquier momento con el enlace de baja o respondiendo con la palabra BAJA. Remitente: {{remitente_email}}
TXT,
                'cta_etiqueta' => 'Contestar con una palabra',
                // The FIRST ask is a word, not a 31-step form: the button
                // opens the mail client with the subject ready. The answer
                // arrives at the manual mailbox and is placed as a label
                // (Captar, Contestar, Seguimiento o Presupuestos).
                'cta_url' => '{{CONTESTAR_LINK}}',
                'etapa_destino' => 'Enviado',
            ],
            [
                'orden' => 3,
                'tipo' => 'comercial',
                'espera_dias' => 5,
                'condicion' => [],
                'asunto' => 'La última vez que dijo "esto lo miro luego"',
                'asunto_b' => 'De 50 minutos a 3 y medio',
                'asunto_c' => 'Una hora a la semana en una sola tarea',
                'preheader' => 'El tiempo no se lo quita el diagnóstico: se lo devuelve.',
                'cuerpo' => <<<'TXT'
Cordial saludo, {{nombre}}:

El motivo más honesto para no hacer esto es el tiempo. Lo voy a tacklear de frente.

En la empresa de herrajes, filtrar y preparar la información de un cliente nuevo eran casi una hora de trabajo manual cada vez. Con la información registrada en su sitio, ese mismo trabajo son tres minutos y medio. No fue una herramienta nueva: fue dejar de buscar lo que ya estaba escrito.

Ese es el punto del diagnóstico de {{SENDER_NAME}}: no cambia su forma de trabajar ni le pide instalar nada. Revisa, con cinco preguntas, en qué está su gestión digital: qué está documentado, qué se puede demostrar y qué todavía depende de la memoria de alguien.

Tres semanas después de los correos, la empresa todavía tiene el mismo equipo. Lo que cambia es dónde está lo que el equipo sabe.

Son veinte minutos, y el resultado es suyo: le sale un mapa de qué parte de su gestión ya es defendible y por dónde empezar. Si al salir ve que ya está bien, ese es un resultado igual de útil.

Si quiere ver el mapa de su empresa: {{DIAGNOSTICO_LINK}}

Un cordial saludo,

{{SENDER_NAME}}

PS. En dos días le cuento exactamente qué va a ver cuando haga el diagnóstico, paso por paso. Y le aviso: son veinte minutos, no una hora.

--
Puede darse de baja de estos mensajes con este enlace: {{UNSUBSCRIBE_LINK}}

Este mensaje se envía a {{nombre}} ({{email}}) porque {{empresa}} aparece en el registro público de autoevaluación de estándares mínimos SG-SST del Ministerio de Trabajo o se registro a alguna de nuestras listas de correo (deseguridad.net o Tecnoinnsoft.com). Tecnoinnsoft trata sus datos personales para enviarle este mensaje y, si usted lo autoriza, comunicaciones sobre el diagnóstico digital. El diagnóstico es gratuito y al registrarse en {{DIAGNOSTICO_LINK}} queda registrado su consentimiento. Puede pedir la supresión de sus datos en cualquier momento con el enlace de baja o respondiendo con la palabra BAJA. Remitente: {{remitente_email}}
TXT,
                'cta_etiqueta' => 'Hacer el diagnostico',
                'cta_url' => '{{DIAGNOSTICO_LINK}}',
                'etapa_destino' => 'Enviado',
            ],
            [
                'orden' => 4,
                'tipo' => 'comercial',
                'espera_dias' => 7,
                'condicion' => [],
                'asunto' => 'Si me lo preguntara un amigo',
                'asunto_b' => '¿Y qué pasa en esa sesión de diagnóstico?',
                'asunto_c' => 'Lo que va a pasar, minuto a minuto',
                'preheader' => 'Lo que va a pasar, minuto a minuto. Sin letra pequeña.',
                'cuerpo' => <<<'TXT'
Cordial saludo, {{nombre}}:

Le voy a escribir como se lo contaría a un amigo, porque es la duda que todos tenemos y casi nadie formula.

"¿Me van a intentar vender un software carísimo?"

No. El diagnóstico revisa lo que usted ya usa. Le decimos qué se puede demostrar y qué no, y si no hay nada que cambiar, se lo decimos. La venta, si la hay, viene después y solo si usted quiere.

"¿Cuánto tiempo me va a quitar?"

Veinte minutos. Con cinco preguntas y un mapa. Sin instalar nada.

"¿Y si me lo tengo que pensar?"

Esto no es una llamada de venta y no hay ninguna llamada: es un diagnóstico gratuito con un resultado escrito por usted. Si hoy no es el momento, no pasa nada: sigue disponible.

"¿Y si sale mal?"

Un diagnóstico no sale mal: sale con lo que hay. Si sale bien, tiene un mapa. Si sale mal, tiene un mapa igual. El único resultado malo sería que su gestión ya estuviera en orden y usted se lo pierde por no mirarlo.

Si quiere ver el mapa de su empresa: {{DIAGNOSTICO_LINK}}

Un cordial saludo,

{{SENDER_NAME}}

PS. Lo peor que le puede pasar en esta sesión es descubrir que sus procesos ya están optimizados y quedarse con la duda gratis. En dos días le escribo por última vez en esta serie, y le cuento cómo seguimos en contacto sin molestarle.

--
Puede darse de baja de estos mensajes con este enlace: {{UNSUBSCRIBE_LINK}}

Este mensaje se envía a {{nombre}} ({{email}}) porque {{empresa}} aparece en el registro público de autoevaluación de estándares mínimos SG-SST del Ministerio de Trabajo o se registro a alguna de nuestras listas de correo (deseguridad.net o Tecnoinnsoft.com). Tecnoinnsoft trata sus datos personales para enviarle este mensaje y, si usted lo autoriza, comunicaciones sobre el diagnóstico digital. El diagnóstico es gratuito y al registrarse en {{DIAGNOSTICO_LINK}} queda registrado su consentimiento. Puede pedir la supresión de sus datos en cualquier momento con el enlace de baja o respondiendo con la palabra BAJA. Remitente: {{remitente_email}}
TXT,
                'cta_etiqueta' => 'Ver lo que va a ver',
                'cta_url' => '{{DIAGNOSTICO_LINK}}',
                'etapa_destino' => 'Enviado',
            ],
            [
                'orden' => 5,
                'tipo' => 'comercial',
                'espera_dias' => 9,
                'condicion' => [],
                'asunto' => 'Esto ya lo miro en enero',
                'asunto_b' => 'Se acaba la serie, no la puerta',
                'asunto_c' => 'El diagnóstico sigue disponible (y es gratis)',
                'preheader' => 'El último correo de esta serie. Con el boletín para seguir en contacto y el diagnóstico siempre disponible.',
                'cuerpo' => <<<'TXT'
Cordial saludo, {{nombre}}:

Este es el último correo de esta serie, como le prometí en el anterior, así que cumplo. Pero cerrar esta serie no es cerrar la puerta.

Le escribí {{envios_texto}} por una razón: el caso de la empresa de herrajes no es raro. La mayoría de las empresas que pierden una oportunidad grande no la pierden por lo que hacen, sino por no poder demostrarlo cuando se lo piden. Y eso se resuelve antes de que la oportunidad llegue, no después.

Lo que no se resuelve solo es el tiempo que se sigue postergando. Cada mes que pasa sin revisar su gestión es un mes en que la próxima oportunidad llega y la información sigue sin estar donde la piden. El diagnóstico sigue disponible y sigue siendo gratis: {{DIAGNOSTICO_LINK}}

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
        ]);
    }
}
