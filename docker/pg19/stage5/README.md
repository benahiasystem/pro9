# Etapa 5 de SAB local en PostgreSQL 19

El inventario de la central y de las dos empresas se obtiene de pg_catalog en transacciones de lectura. Los tres JSON incluyen definición, nulabilidad y cantidad de nulos por columna, valores por defecto, intercalación, restricciones, acción de borrado e índices con su definición. Las restricciones NOT NULL se representan en las columnas. La ausencia de un índice único se revisa en el contexto de cada clave de negocio.

## Reproducción

Desde el worktree dedicado, con el proyecto sab19-dev en marcha y A y B sintéticas, se usan estos comandos en orden. Ejecutar cada medición por separado para evitar interferencias. El último comando recibe el directorio privado impreso por la medición.

```sh
python3 -B docker/pg19/stage5/review.py
python3 -B docker/pg19/stage5/exact.py
python3 -B docker/pg19/stage5/measure.py
python3 -B docker/pg19/stage5/report.py ../.sab19-dev/sab19_perf_IDENTIFICADOR
```

El laboratorio comprueba la propiedad del proyecto, la versión, la identidad privada del clúster y las dos empresas. Obtiene solo el esquema mediante pg_dump y carga datos nuevos con las FK activas. Cada base de ensayo lleva un sufijo aleatorio y se elimina al finalizar comprobando su OID. Los archivos de medición y los planes quedan en el directorio privado del worktree. Los volúmenes, CPU, configuración y memoria son los del propio PostgreSQL 19. Las restauraciones de medida usan exclusivamente el lote sintético y bases efímeras en el mismo servidor.

## Carga y criterio

La central sintética contiene dos dominios. La empresa incluye 12.000 productos, cuatro depósitos, 48.000 saldos con 6,25 % positivos por depósito, 500 clientes, 20 vendedores, 14.600 sesiones de caja y 43.800 notas con un pago y un movimiento por nota. Los filtros se basan en HostnameRepository, PosController, InventoryController, los pagos de notas, los reportes por fecha de emisión y CashLedger. Son consultas SQL representativas con pgbench y protocolo preparado. La agregación por moneda mide el acceso por fecha. No representa el cálculo final de SAB con fracciones. El alta mide la inserción de una cabecera. La muestra usa marcadores JSON mínimos, una moneda, una tasa, un estado y tres pagos por sesión. Las mediciones excluyen interfaz, red externa, permisos de usuarios finales y tiempos de PHP.

Cada variante parte del mismo archivo sintético, con VACUUM ANALYZE. Se alterna el orden base/fecha, fecha/base, base/fecha. Solo cambia el índice temporal sobre sale_notes(date_of_issue). Para cada flujo hay 1, 5 y 20 conexiones con hasta cinco hilos, semilla fija y tres rondas. Se conserva por separado la primera operación de cada conexión. La caché del sistema operativo y los buffers pueden estar calientes ya en la primera lectura. Los percentiles usan las 40 transacciones siguientes por cliente y rango más cercano. El rendimiento se calcula entre el inicio y el fin de esas operaciones. Hay 40, 200 y 800 muestras calientes por ronda, respectivamente. El p99 con un cliente corresponde al máximo de esas 40 observaciones.

La comparación usa la mediana de tres p95 y cuenta los pares con más del 5 % de regresión a igual concurrencia. Una regresión se considera reproducible si supera el umbral en la mediana y en al menos dos pares de tres. Se controla cada flujo, incluso el dominio como referencia de variación del entorno. Los planes de EXPLAIN ANALYZE usan parámetros centrales del rango y transacciones revertidas. Se muestrean esperas de bloqueo mediante pg_stat_activity durante pgbench. Las esperas breves pueden escapar al muestreo. Los bytes WAL son del clúster durante la ventana, incluidos posibles procesos de fondo. Las estadísticas acumuladas de tuplas incluyen carga y mantenimiento. Se registra el tamaño del índice por separado, el tamaño de tabla con índices y el de la base.

Cada ensayo de escritura utiliza una serie aparte, con reinicio entre concurrencias dentro del laboratorio. Tras cada tanda se controlan cantidades de registros, total por fila, tasa, fecha, códigos, cobros, inventario, índices y restricciones. La restauración cronometrada incluye transferencia local y pg_restore del archivo sintético, con verificación posterior de los mismos controles.

## Evidencias

- `evidence/runs.csv` contiene cada ejecución y sus primeras latencias en microsegundos, p50, p95 y p99 en microsegundos, transacciones por segundo, esperas de bloqueo observadas, errores y WAL en bytes.
- `evidence/summary.csv` presenta las medianas por flujo y concurrencia. `evidence/plans.json` reúne los planes con buffers y WAL.
- `evidence/storage.csv` recoge los bytes de base, tabla con índices e índice candidato, filas insertadas, actualizadas, eliminadas y bloqueos mutuos en ese orden en sizes. También incluye bytes de archivo y milisegundos de restauración.
- Los archivos de control contienen recuento de notas, suma, tasas mínima y máxima, seis contadores de discrepancias y recuentos de cobros y movimientos. Los registros privados de pgbench quedan fuera de Git.
