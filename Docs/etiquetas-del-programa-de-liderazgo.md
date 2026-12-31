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

1. **La reserva no marca.** Hoy solo el test (formulario 21) dispara el evento. El formulario de
   reserva (22) no marca nada, así que `Reservó el lugar` no existe todavía. La salida es
   **paramétrica**: un ajuste en el panel del funnel con los **formularios que marcan el CRM**
   (por defecto 21; se le añade 22 cuando la reserva esté lista).
2. **La audiencia de una campaña no se puede filtrar por etiqueta.** Hoy es una lista
   materializada (`frio_suscriptor`). Con las etiquetas, "los que hicieron el test y no han
   reservado" tiene que ser una audiencia seleccionable, no una lista que alguien arma a mano.
3. **No hay notificaciones por etiqueta.** Es el segundo uso que justificaba el sistema.

## Las etiquetas heredadas (TIS)

`Captar` · `Contestar` · `Seguimiento` · `Presupuestos` son los **estados de la conversación
comercial de TIS**, no del programa de liderazgo: viven en la misma tabla pero son otra familia.
No se mezclan con estas.
