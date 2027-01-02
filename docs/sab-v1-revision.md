# API de integración comercial y catálogo POS

## Resultado medible

El catálogo POS consultado por HTTP sobre PostgreSQL desechable mantuvo el mismo SHA-256 con 1.000 y 10.000 documentos. Los casos usan tres solicitudes previas y treinta mediciones por volumen bajo el perfil de referencia. Se exige HTTP 200 en todas las respuestas y se toma la muestra 29 al ordenar los 30 tiempos.

| Documentos en la base | p95 anterior | Ronda 1 | Ronda 2 | Ronda 3 | Ronda 4 | Ronda 5 | Límite | Consultas máximas |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 1.000 | 348,10 ms | 250,35 ms | 231,78 ms | 227,30 ms | 220,05 ms | 248,77 ms | 510,17 ms | 28 |
| 10.000 | 419,73 ms | 234,16 ms | 217,27 ms | 251,20 ms | 262,48 ms | 239,18 ms | 370,90 ms | 28 |

La mediana del p95 de las cinco rondas con 10.000 documentos fue de 239,18 ms. El tiempo bajó un 43,0 % frente a los 419,73 ms medidos antes de optimizar el arranque. Incluso la ronda más lenta quedó 108,42 ms por debajo del presupuesto de la prueba. El [registro de muestras](./sab-v1-catalogo.json) conserva los tiempos, la huella y la referencia de cada ronda.

Las dos últimas corridas verificaron la presencia del producto de referencia y la estabilidad de cada respuesta, incluido el calentamiento. La última prueba además cotejó la huella de ambos volúmenes con la de referencia de PostgreSQL y Tenancy 2. La solicitud histórica GET /pos/items?input=MOCK mide el listado inicial del POS porque el filtro del controlador se llama input_item. El volumen corresponde al historial de documentos de la empresa. La sincronización incremental del catálogo offline tiene su propia ruta.

**Prueba de lectura concurrente.** Se generaron treinta usuarios con treinta credenciales de vida corta. Cada cliente pidió las primeras cinco unidades de medida. Las 30 consultas respondieron con HTTP 200 y devolvieron los mismos cinco elementos. El servidor PHP de desarrollo atendió las lecturas en serie y registró un p95 de 4.777,01 ms con la espera incluida. Para dimensionar la instalación deben medirse por separado los trabajadores FPM y los usuarios interactivos.

**Prueba de sincronización.** Cinco lotes de veinte notas de venta se enviaron dos veces completos al mismo establecimiento con UUID de venta y clave de pago por registro. Se conciliaron los identificadores, correlativos, pagos, caja, inventario y suma exacta en 61,1 s. El ensayo obtuvo 100 identificadores y 100 números de nota únicos. El saldo de stock bajó exactamente 200 unidades y los cobros sumaron Bs. 23.200,00. Las llamadas se hicieron en una empresa desechable con envío de correo, HKA y conexión a equipos físicos interceptados.

**Aislamiento con dos empresas.** En cada volumen se sincronizaron dos servidores HTTP de PHP CLI contra una base central y dos bases PostgreSQL independientes. Cada dominio recibió 15 consultas simultáneas de usuarios distintos a GET /api/v1/company. Se verificó el nombre de la empresa en cada respuesta y se cruzaron las credenciales de los dominios. Se emplearon 30 usuarios nuevos en cada ronda. El p95 incluye la espera del servidor. Cada empresa generó un CSV de documentos con orden por id y se cotejó la secuencia completa.

| Documentos por empresa | Lecturas correctas | Accesos cruzados rechazados | p95 conjunto | Filas exportadas en las dos empresas |
| --- | --- | --- | --- | --- |
| 1.000 | 30 de 30 | 2 de 2 | 2.540,44 ms | 2.000 |
| 10.000 | 30 de 30 | 2 de 2 | 2.533,18 ms | 20.000 |

## Verificación del código candidato

La batería de 324 pruebas con 38.057 aserciones se ejecutó con PostgreSQL temporal sobre una red Docker exclusiva. Verificó la instalación, rollback y segunda instalación, los contratos de columnas y claves vigentes, series concurrentes y la conciliación de los lotes. Incluyó las comprobaciones HTTP de la clave, acceso por recurso y módulo, operación repetida, bloqueo fiscal, PDF y documento fuera de alcance. Dos dominios sintéticos adicionales ejercitan el registro de rutas. La prueba de categorías recorre por HTTP el alta, la consulta, la edición y la baja. La prueba de datos compila las consultas de los directorios y ejecuta la escritura de los reportes. Los casos de emisión HKA se ejercitan con respuestas locales simuladas.

La ampliación HTTP ejercitó la creación, consulta, edición y anulación de un gasto por Bs. 3,03. Un total incongruente devolvió 422 y la edición posterior a la anulación devolvió 409. Se verificaron las cuentas de cobro propias y ajenas, el traslado de un ítem a un almacén ajeno y el rechazo de la edición fuera de sede. En el módulo comercial se creó y actualizó un plan en VES. Tras la inscripción, SAB generó una orden por Bs. 232,00. SAB registró el primer rechazo de la orden y devolvió 409 al repetirlo con una clave distinta. El plan vinculado quedó protegido contra borrado. Las solicitudes de cobro y notificación se rechazaron con los permisos externos desactivados.

El entorno HTTP procesó la cola de base de datos con un trabajador de Laravel después de responder 202. Se verificaron la transición de pendiente a listo, el SHA-256 del archivo privado, la denegación de otra credencial del mismo operador y el estado 410 por caducidad. La prueba de volumen con dos empresas utilizó directamente el generador CSV.

Otra verificación del catálogo y la API incluyó ocho pruebas con 4.245 aserciones. Un precio de 1.234,123456789123 se guardó y devolvió como cadena decimal exacta. También se comprobó el mínimo de existencia de 0,000000000001 y la exclusión de medios de pago ligados a una cuenta de otra sede. La prueba repitió los cinco lotes de ventas por HTTP y concilió las 100 ventas en 67,9 segundos.

En la prueba HTTP de movimientos comerciales se creó una compra sin cuotas ni abonos y se guardó un pedido con un anticipo de Bs. 1,00. Un anticipo de Bs. 233,00 sobre un pedido de Bs. 232,00 produjo 422 y revirtió el alta. Un conteo de anticipos obsoleto devolvió 409. El intento de sustituir el anticipo y las ediciones de una nota de venta con pagos conservaron los cobros registrados.

La factura nativa v1 rechazó una descripción ausente, una serie ajena y la petición de cambio del catálogo sin alcance. Con una serie vacía autorizada por SAB y la misma clave de idempotencia, dos envíos generaron una sola factura y un solo pago. La transferencia de 0,000000000001 unidades a la segunda sucursal y la compensación restauraron el stock de ambos almacenes. El servidor rechazó el traslado sin el permiso de destino y el segundo intento de compensación. El exportador de artículos generales denegó el acceso a un operador con notas de venta y sin permiso de listado de facturas.

## Cómo leer el contrato

- [OpenAPI y Sync](./sab-v1.openapi.json) registra 272 operaciones sobre 194 rutas de v1. Hay 144 GET, 82 POST, 27 PUT, 16 DELETE y 3 PATCH. Las seis operaciones de sincronización tienen su propio prefijo.
- [Cobertura por método](./sab-v1-coverage.csv) contiene 249 comparaciones. Hay 179 equivalencias directas, 39 adaptadas, 8 restringidas y 23 incompatibles con el marco fiscal de Venezuela. Cada fila enlaza el método de referencia con la operación OpenAPI y su prueba de registro. Las operaciones específicas de SAB se enumeran también en OpenAPI.
- La prueba del registro por dominio produjo 14 métodos en la [sede central](./sab-api-central.json) y 390 en cada empresa de los [dominios A](./sab-api-tenant-bbc.json) y [B](./sab-api-tenant-hotel.json). Incluye método, posición, dominio, parámetros, restricciones, nombre, controlador y middleware de los archivos web y API principales. Los 272 verbos v1 pertenecen a las empresas. Las rutas de módulos registrados independientemente requieren revisar el proveedor del módulo.
- [Procedimiento de instalación, acceso y recuperación](./sab-sync-qa.md) describe las variables, el operario, el contrato HTTP, el trabajo asíncrono, la caducidad y las pruebas de piloto.

## Límites de la adaptación

SAB conserva la administración de los logos de sucursal y de medio de cobro en la interfaz de configuración. Esto conserva la identidad de facturas, notas y tickets. La sede del operador identifica la sucursal de las solicitudes y debe mantenerse para garantizar el historial de las series. Los ingresos se concilian con la anulación nativa y el alta independiente. El controlador de alta de ingresos inserta un registro aunque reciba un id. Los métodos de cobro conservan el orden local. Las marcas de tarjeta retiradas son ajenas al catálogo del tenant.

La autenticación externa exige un administrador activo con módulo, nivel y alcance granular. Mantener separados los permisos del dispositivo y los del integrador. Las suscripciones corresponden al módulo comercial de la empresa. Para los cobros, las notas y los estados de emisión se utilizan los importes y políticas fiscales de SAB. Preservar el correlativo, la evidencia de retención, los pagos y los datos de presentación en cada reintento.

## Decisión para el piloto

El catálogo cumplió el presupuesto de latencia y los lotes de venta se conciliaron después del reintento. Mantener el acceso externo desactivado hasta completar la aceptación funcional por empresa. Para el piloto comercial queda medir una hora de carga mixta con varias sucursales, FPM, Redis y trabajadores persistentes. El [plan de QA](./sab-sync-qa.md) detalla cómo comprobar el cambio de empresa, el vencimiento, las descargas de larga duración, las ventas mixtas y el papel de 58 y 80 mm. El anfitrión del piloto debe usar el perfil fiscal de ensayo del contribuyente de prueba. Las pruebas con datos sintéticos interceptan los servicios externos.

## Ejemplos de aceptación y límites

| Operación | Evidencia disponible | Validación en el piloto |
| --- | --- | --- |
| Leer el catálogo con 10.000 documentos | Cinco corridas completas bajo presupuesto, misma huella de respuesta y 28 consultas máximas | Medir en FPM con cajas y reportes simultáneos. |
| Crear y corregir categoría | Alta, consulta, reenvío idéntico, conflicto 409, cambio y baja con una clave por acción | Comparar los efectos en dos empresas y dos sedes. |
| Acceso de integración | Falta de token, clave revocada, cambio de módulo, campos privados, filtro rechazado, vendedor y permiso fiscal desactivado | Verificar los roles comerciales del piloto y la revocación durante la espera en cola. |
| Cobros y notas de venta | Conciliación exacta de 100 ventas y control de caja cerrada | Hacer el corte de red antes y después de la respuesta con dos equipos reales. |
| Series y fiscalidad | Pruebas de concurrencia, cálculo exacto, IVA e IGTF, rechazo de escritura fiscal deshabilitada | Validar los controles y la representación del perfil de ensayo, con el emisor simulado. |
| Reportes | Diez generadores, cola PostgreSQL, descarga privada y caducidad | Probar la revocación durante la espera en un trabajador persistente y su recuperación tras una interrupción. |

## Cómo reproducir

Usar el perfil de pruebas aislado del [procedimiento](./sab-sync-qa.md). Ejecutar el generador con la ruta local al archivo oficial de referencia.

~~~bash
php scripts/integration_contract.php "$PRO95/routes/api-crud.php"
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_DRIVER=array SAB_ROUTE_INVENTORY=1 vendor/bin/phpunit --do-not-cache-result --filter test_integration_routes_are_private_and_match_the_versioned_contract tests/Unit/PublicDocumentSearchRoutesTest.php
php scripts/test_postgresql.php --skip-build -- --do-not-cache-result --filter 'TenantIntegrationRoutesTest|TenantDirectoryPostgresTest|test_production_http_routes_authentication_replay_reassignment_and_pdf|TenantMigrationOrderContractTest|test_postgresql_schema_preserves_all_columns_nullability_defaults_and_identity_contracts'
php scripts/test_postgresql.php --skip-build -- --do-not-cache-result --filter test_integration_readers_share_neither_company_nor_credentials
SAB_TEST_CLI_PROFILE=:/var/www/sab/docker/benchmark php scripts/test_postgresql.php --skip-build -- --do-not-cache-result --filter test_pos_catalog_p95_matches_the_postgresql_tenancy2_reference
~~~

El inventario solo se escribe si se activa la variable en una copia de trabajo de ensayo. La regeneración del contrato y la matriz usa los nombres de ruta y las reglas de acceso locales. Ejecutar el script de comparación exclusivamente con la referencia auditada. Los resultados de las pruebas de contrato acreditan resolución de métodos y permisos. La prueba HTTP utiliza una empresa sintética, servicios externos interceptados, CRUD de categorías, control de credenciales, facturación, caja, reenvío, PDF e impresión. El contrato de PostgreSQL ejecuta las proyecciones, las columnas de cada clase de pago y los diez generadores de reportes.
