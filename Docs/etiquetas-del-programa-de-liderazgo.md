# Etiquetas del programa de liderazgo (taxonomía)

> **Por qué**: el CRM ya tenía la maquinaria (`etiquetas` + `contacto_etiqueta`) y **nadie la
> usaba**: las cuatro etiquetas heredadas (Captar, Contestar, Seguimiento, Presupuestos) tenían
> **0 contactos**. Las etiquetas son la herramienta para **segmentar**, **notificar** y
> **priorizar** sin tocar código: por eso tienen taxonomía y reglas, no son un campo suelto.

## Tres familias, tres propósitos

| Familia | Etiquetas | Para qué sirve | Quién las pone |
|---|---|---|---|
| **Estado** (prioridad) | `Hizo el test` · `Reservó el lugar` | **Priorizar**: a quién se llama primero | El funnel (evento del CRM) |
| **Segmento** (programa) | `Test de Liderazgo` · `Ruta A` … `Ruta D` | **Segmentar**: una campaña para una ruta, un mensaje para un cuadrante | El funnel (evento del CRM) |
| **Interés** (nivel) | `Curso` · `Suscripción` · `In-company` | **Notificar y offers**: saber qué nivel le interesa a cada uno | El funnel, cuando el pago se confirme |

## Las reglas

1. **Una etiqueta es un hecho, no un estado del chicharrón.** "Hizo el test" y "Reservó el lugar"
   pueden coexistir durante un rato; lo que no puede es contradecirse.
2. **La prioridad es el orden de la familia de estado**, no un campo aparte: quien tenga
   `Reservó el lugar` va antes que quien solo tenga `Hizo el test`.
3. **La transición mueve la etiqueta**: cuando llega la reserva, el CRM **agrega**
   `Reservó el lugar` y **quita** `Hizo el test`. Así la lista de prioridad se mantiene sola.
4. **Segmento e interés no se mezclan**: `Ruta C` dice en qué cuadrante está la persona;
   `Suscripción` dice qué le interesa comprar. Una campaña puede filtrar por las dos.

## Lo que hoy no funciona (y hay que cerrar)

1. ~~**La reserva no marca**~~ → **cerrado**: el plugin publica `funnel.reserva_creada` desde el
   formulario de reserva y el CRM mueve la prioridad (`Reservó el lugar` entra, `Hizo el test`
   sale; `Test de Liderazgo` y `Ruta X` se quedan) y mueve la empresa a la etapa
   `Reservó el lugar`. Es **paramétrico**: el formulario del test sale del producto
   (`TIS_Liderazgo_GF::formulario_id()`) y el de reserva del ajuste
   `reserva_formulario_id` (panel del funnel → Pasarelas → Eventos; 0 = ninguno). La lectura
   del lead va por la **etiqueta visible** del campo (no por el id), así que el mismo código
   sirve en dev y en producción.
2. ~~**La audiencia de una campaña no se puede filtrar por etiqueta**~~ → **cerrado**: la
   audiencia se calcula con `AudienciaFrioService` a partir de los `criterios` de la campaña
   (que existían desde el principio pero nadie leía) y ahora entiende etiquetas:
   - `etiquetas`: el contacto tiene **todas** estas etiquetas.
   - `excluir_etiquetas`: el contacto **no** tiene ninguna (así sale quien ya reservó).
   - `solo_cotizaciones`: la persona que pidió la cotización más reciente de su empresa, solo
     de la línea de la campaña (`marca`), una por empresa y **un correo = un destinatario**
     (si el mismo correo cotizó para varias empresas, se queda con la cotización más
     reciente: el preflight marca los correos repetidos como falla).
   - `area_tic` y `excluir_personas_naturales`: los criterios viejos de TIS.
   Se proyecta con `php artisan frio:audiencia <campaña>` (`--preview` solo cuenta;
   `--purgar` saca de la campaña a quien ya no está en la audiencia, solo si no tiene envíos).
   Un **buzón que ya rebotó** (`email_rebote`) nace excluido al proyectar: un rebote es del correo,
   no de la campaña.
   La base legal de cada suscriptor sale de **por qué lo tenemos**: el registro en el test es el
   consentimiento (`registro_test_liderazgo`), la cotización es `b2b_institucional` y el
   registro público queda con autorización pendiente.
3. **No hay notificaciones por etiqueta.** Es el segundo uso que justificaba el sistema.

## Las etiquetas heredadas (TIS)

`Captar` · `Contestar` · `Seguimiento` · `Presupuestos` son los **estados de la conversación
comercial de TIS**, no del programa de liderazgo: viven en la misma tabla pero son otra familia.
No se mezclan con estas.
