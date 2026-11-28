# Revisión de pendientes de exactitud en facturación

Alcance tomado literalmente de `config/exact_audit_scopes.json` (`billing`), con las exclusiones de archivos y métodos configuradas. No incluye Contabilidad. Fuente de casos: auditorías PHP y JavaScript guardadas el 27 de noviembre de 2026, rama `codex/cierre-laravel10-tenancy2`, HEAD `128dcf756`.

La lista individual completa incluye los 6.310 pendientes de billing: ID, archivo, línea, símbolo, operación, expresión, categoría contextual, motivo y cinco líneas de contexto. La clasificación identifica el tipo de operación y su riesgo probable. Cada entrada conserva una acción de revisión, porque el contexto estático no sustituye la validación funcional del consumidor.

## PHP

Pendientes en billing: 3815 en 178 archivos.

Clasificaciones:
- control técnico/validación: 567
- dinero/operación comercial: 872
- cantidades/unidades/inventario: 32
- requiere lectura semántica adicional: 589
- presentación/formato: 404
- dinero/operación comercial+cantidades/unidades/inventario: 168
- dinero/operación comercial+cantidades/unidades/inventario+presentación/formato: 115
- dinero/operación comercial+presentación/formato: 1062
- cantidades/unidades/inventario+presentación/formato: 6

Acciones:
- clasificación por expresión y contexto, revisar contrato de uso: 2708
- revisar cálculo y consumidor: 518
- sin clasificar con evidencia automática: 589

## JavaScript

Pendientes en billing: 2495 en 71 archivos.

Clasificaciones:
- presentación/formato: 132
- dinero/operación comercial: 922
- requiere lectura semántica adicional: 516
- control técnico/validación: 429
- dinero/operación comercial+cantidades/unidades/inventario: 165
- dinero/operación comercial+presentación/formato: 274
- cantidades/unidades/inventario+presentación/formato: 13
- dinero/operación comercial+cantidades/unidades/inventario+presentación/formato: 29
- cantidades/unidades/inventario: 15

Acciones:
- clasificación por expresión y contexto, revisar contrato de uso: 1342
- sin clasificar con evidencia automática: 516
- revisar cálculo y consumidor: 637

## Regla de lectura

Se marcaron los campos monetarios por nombres de importe, precio, total, saldo, tasa, cobro, impuesto y equivalentes. Cantidades incluyen cantidades, unidades, lotes y existencias. Presentación incluye formato, representación numérica, redondeo para salida, etiquetas y documentos impresos. Los demás casos se clasificaron como control solo cuando la expresión/proof apunta a identidad, estado, tipo, índice o límites de colección. El inventario conserva los Todos los casos tienen una categoría contextual inicial. Los que se refieren a cálculo comercial requieren comprobar el contrato completo del consumidor antes de aprobarlos.

Este resultado cumple la clasificación inicial de cada pendiente. Las filas marcadas para revisar cálculo requieren confirmar la cadena completa desde entrada hasta persistencia/salida antes de decidir si hay defecto o solo uso intencional.


Corrección del conteo preliminar comunicado anteriormente: el filtro aplicado a la lista reducida omitió filas por un error en el procesamiento auxiliar. El conteo autoritativo es el campo scope.pending de las salidas de auditoría: 3.815 PHP y 2.495 JavaScript. Este inventario incluye esos 6.310 registros completos dentro de billing.


## Revisión de los casos inicialmente ambiguos

Los casos inicialmente ambiguos se recorrieron de nuevo usando el método, la expresión y el contexto de cinco líneas. Se asignó el dominio probable como presentación PDF/Vue, cantidad e inventario, control de flujo/validación o dinero/operación comercial, y se añadió el motivo por registro al inventario JSON. Las categorías de control que afectan tipo documental, estado, moneda o destino de pago quedan señaladas para validar el consumidor fiscal antes de aprobar el registro.
