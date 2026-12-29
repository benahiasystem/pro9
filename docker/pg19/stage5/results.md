# Etapa 5 · Resultados y decisión

**Se conserva el esquema generado.** Se ensayó un índice B-tree en la fecha de emisión de notas, solo en copias sintéticas. Mejoró el reporte semanal en los nueve pares de mediciones. Tres combinaciones de otros flujos superaron el límite de regresión del 5 % en la mediana y en dos de tres pares. El dominio se midió en otra base idéntica y también fluctuó. Esto impide atribuir los retrocesos al índice, pero el ensayo no superó el criterio de aceptación. La comparación amerita una carga más prolongada antes de aplicar una migración. Se retiraron las bases de ensayo y se comprobó que no quedaba el índice en A ni B.

## Rendimiento SQL

Mediana de tres p95 en milisegundos, con las primeras ejecuciones de cada conexión separadas. En cada celda figura la referencia seguida del ensayo con índice. Para el desglose de p50, p99, primeras operaciones, rendimiento, WAL y regresiones, véase el [resumen de mediciones](evidence/summary.csv).

| Flujo | 1 usuario | 5 usuarios | 20 usuarios |
| --- | ---: | ---: | ---: |
| Dominio | 0,133 → 0,145 | 0,143 → 0,156 | 1,164 → 0,996 |
| Catálogo | 0,229 → 0,226 | 0,279 → 0,270 | 2,349 → 1,707 |
| POS | 0,705 → 0,566 | 0,862 → 0,774 | 3,873 → 3,680 |
| Cobros | 0,174 → 0,174 | 0,294 → 0,344 | 2,035 → 1,613 |
| Inventario | 1,228 → 1,149 | 1,985 → 1,715 | 9,555 → 9,178 |
| Reporte semanal | 8,278 → 1,263 | 12,501 → 1,685 | 79,350 → 8,715 |
| Cierre de caja | 0,235 → 0,205 | 0,393 → 0,391 | 2,978 → 1,713 |
| Alta de nota | 2,212 → 2,116 | 3,133 → 3,135 | 8,293 → 7,976 |

Se midieron 144 ejecuciones completas de pgbench, con 51.168 operaciones, incluidas 1.248 iniciales. Cero errores de transacción, cero bloqueos mutuos y cero procesos observados esperando bloqueos en el muestreo. Se guardaron 48 planes. La primera lectura se mide por conexión, con caché del servidor compartida. Los tiempos son del motor SQL con carga sintética y no estiman la duración de una venta completa en la interfaz.

En los tres planes del reporte el acceso pasó de recorrido secuencial a lectura por mapa de bits sobre perf_fecha. Los bloques encontrados en memoria pasaron de 1.555 a 74. A veinte usuarios la mediana pasó de 454 a 3.528 consultas por segundo. El p95 del reporte mejoró un 84,74 %, un 86,52 % y un 89,02 % a 1, 5 y 20 usuarios, respectivamente.

El p95 de dominio aumentó 9,02 % y 9,09 % con 1 y 5 usuarios. En cobros subió 17,01 % con 5 usuarios. Las diferencias absolutas de las tres medianas fueron 12, 13 y 50 microsegundos. En el alta con 20 usuarios el rendimiento pasó de 3.541 a 3.085 operaciones por segundo y la mediana de WAL por tanda pasó de 2.117.664 a 2.171.816 bytes. El p95 de esa alta bajó un 3,82 %. La variación de la máquina afecta incluso a consultas sin cambios de plan.

El índice ocupó 328 KiB. La mediana de tamaño total de notas pasó de 28.598.272 a 28.934.144 bytes. La restauración local de la empresa sintética pasó de 11,531 a 12,183 segundos de mediana. Los intervalos fueron 11,417–11,840 y 11,334–16,636 segundos. Se compararon los recuentos, sumas y controles de cada una de las seis restauraciones con su lote de origen.

## Integridad y precisión

Las seis series partieron de 43.800 notas. Cada tanda final dejó 44.620 cabeceras en su copia, con los 43.800 cobros y movimientos iniciales. Los controles detectaron cero discrepancias en los importes representados, las tasas, los códigos, las fechas, los cobros y las cantidades de inventario. Las operaciones sintéticas de escritura se limitaron a cabeceras independientes, fuera de la serie de cobros.

En otra copia se probó el 29 de febrero de 2024, el paso de año a medianoche, la tasa 0,00000001, el código 00000001 y los máximos de numeric(30,12) y numeric(18,8). PostgreSQL rechazó el desbordamiento y el número completo repetido. La operación de borrado eliminó en cascada el pago y la reversión lo recuperó. Se observó redondeo de 0,1234567891236 a 0,123456789124 al superar doce decimales. La fracción sintética 1/3 se leyó desde el snapshot con Decimal::readRequired y al multiplicarla por tres dio exactamente uno. La representación decimal almacenada fue 0,333333333333. Se utilizaron cadenas y aritmética racional para los valores de negocio.

La copia aceptó dos personas con el mismo número 000000001 al dejar nulo el tipo externo y dos notas con número nulo en la misma serie. Son comportamientos reproducidos en la base de datos. La validación de formularios y la política sobre borradores pueden imponer reglas adicionales. No se cambió ninguna regla de unicidad. Véanse el [inventario comentado](design.md), la [metodología](README.md) y los [planes de consulta](evidence/plans.json).
