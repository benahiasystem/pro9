# API de integración comercial y catálogo POS

## Resultado medible

El catálogo POS consultado por HTTP sobre PostgreSQL desechable mantuvo el mismo SHA-256 con 1.000 y 10.000 documentos. Los casos usan tres solicitudes previas y treinta mediciones por volumen bajo el perfil de referencia. Se aplica el percentil 95 de la muestra de respuestas correctas.

| Documentos en la base | p95 antes del cambio de arranque | p95 con CRUD v1 | Repetición final | Presupuesto | Consultas máximas |
| --- | --- | --- | --- | --- | --- |
| 1.000 | 348,10 ms | 250,35 ms | 231,78 ms | 510,17 ms | 28 |
| 10.000 | 419,73 ms | 234,16 ms | 217,27 ms | 370,90 ms | 28 |

En el primero de los [dos ensayos sobre la ampliación CRUD](./sab-v1-catalogo.json), con 10.000 documentos el tiempo se redujo un 44,2 % y quedó 136,74 ms por debajo del límite. Los presupuestos provienen de la referencia del repositorio. El ensayo mide GET /pos/items?input=MOCK. Los 10.000 registros corresponden al historial de documentos de la empresa. El ensayo incremental de catálogo offline tiene una ruta diferente. La prueba de treinta credenciales utiliza el servidor PHP de desarrollo local, con un único proceso que serializa el servicio. Su objeto es comprobar respuestas consistentes al concurrir actores.

**Prueba de lectura concurrente.** Se generaron treinta usuarios con treinta credenciales de vida corta. Cada cliente pidió las primeras cinco unidades de medida. Las 30 consultas respondieron con HTTP 200 y devolvieron los mismos cinco elementos. La prueba observó un p95 de 4.777,01 ms, incluida la espera del servidor de pruebas. Para dimensionar la instalación deben medirse por separado los trabajadores FPM y los usuarios interactivos.

**Prueba de sincronización.** Cinco lotes de veinte notas de venta se enviaron dos veces completos al mismo establecimiento con UUID de venta y clave de pago por registro. Se conciliaron los identificadores, correlativos, pagos, caja, inventario y suma exacta en 59,0 s. El ensayo obtuvo 100 identificadores y 100 números de nota únicos. El saldo de stock bajó exactamente 200 unidades y los cobros sumaron Bs. 23.200,00. Las llamadas se hicieron en una empresa desechable con envío de correo, HKA y conexión a equipos físicos interceptados.

## Verificación del código candidato

La batería de 117 pruebas con 34.832 aserciones se ejecutó con PostgreSQL temporal sobre una red Docker exclusiva. Verificó la instalación, rollback y segunda instalación, los contratos de columnas y claves vigentes, series concurrentes y la conciliación de los lotes. Incluyó las comprobaciones HTTP de la clave, acceso por recurso y módulo, operación repetida, bloqueo fiscal, PDF y documento fuera de alcance. Dos dominios sintéticos adicionales ejercitan el registro de rutas. La prueba de categorías recorre por HTTP el alta, la consulta, la edición y la baja. La prueba de datos compila las consultas de los directorios y ejecuta la escritura de los reportes. Las operaciones fiscales externas y el envío de correos requieren sus dobles de entorno.

## Cómo leer el contrato

- [OpenAPI y Sync](./sab-v1.openapi.json) registra 272 operaciones sobre 194 rutas de v1. Hay 144 GET, 82 POST, 27 PUT, 16 DELETE y 3 PATCH. Las seis operaciones de sincronización tienen su propio prefijo.
- [Cobertura por método](./sab-v1-coverage.csv) contiene 249 comparaciones. Hay 179 equivalencias directas, 39 adaptadas, 8 restringidas y 23 incompatibles con el marco fiscal de Venezuela. La lectura de este archivo indica la correspondencia con la versión de referencia y el identificador OpenAPI de cada prueba de registro. Las operaciones específicas de SAB se enumeran también en OpenAPI.
- La prueba del registro por dominio produjo 14 métodos en la [sede central](./sab-api-central.json) y 390 en cada empresa de los [dominios A](./sab-api-tenant-bbc.json) y [B](./sab-api-tenant-hotel.json). Incluye método, posición, dominio, parámetros, restricciones, nombre, controlador y middleware de los archivos web y API principales. Los 272 verbos v1 pertenecen a las empresas. Las rutas de módulos registrados independientemente requieren revisar el proveedor del módulo.
- [Procedimiento de instalación, acceso y recuperación](./sab-sync-qa.md) describe las variables, el operario, el contrato HTTP, el trabajo asíncrono, la caducidad y las pruebas de piloto.

## Límites de la adaptación

SAB conserva la administración de los logos de sucursal y de medio de cobro en la interfaz de configuración. Esto conserva la identidad de facturas, notas y tickets. La sede del operador identifica la sucursal de las solicitudes y debe mantenerse para garantizar el historial de las series. Los ingresos se concilian con la anulación nativa y el alta independiente. El controlador de alta de ingresos inserta un registro aunque reciba un id. Los métodos de cobro conservan el orden local. Las marcas de tarjeta retiradas son ajenas al catálogo del tenant.

La autenticación externa exige un administrador activo con módulo, nivel y alcance granular. Mantener separados los permisos del dispositivo y los del integrador. Las suscripciones corresponden al módulo comercial de la empresa. Para los cobros, las notas y los estados de emisión se utilizan los importes y políticas fiscales de SAB. Preservar el correlativo, la evidencia de retención, los pagos y los datos de presentación en cada reintento.

## Decisión para el piloto

El candidato cumple el presupuesto de latencia y la conciliación de los reintentos. Mantener el acceso externo desactivado hasta completar la aceptación funcional por empresa. El tiempo de la muestra de 30 credenciales corresponde al catálogo de unidades. Para el piloto comercial hacen falta dos empresas de ensayo con sucursales, el servicio FPM, Redis y trabajadores de cola. El [plan de QA](./sab-sync-qa.md) identifica cómo comprobar el cambio de empresa, el vencimiento, las descargas de larga duración, las ventas mixtas y el papel de 58 y 80 mm. El anfitrión del piloto debe usar el perfil fiscal de ensayo del contribuyente de prueba. Las pruebas con datos sintéticos interceptan los servicios externos.

## Ejemplos de aceptación y límites

| Operación | Evidencia disponible | Validación en el piloto |
| --- | --- | --- |
| Leer el catálogo con 10.000 documentos | Ambas corridas completas bajo presupuesto, misma huella de respuesta y 28 consultas máximas | Medir en FPM con cajas y reportes simultáneos. |
| Crear y corregir categoría | Alta, consulta, reenvío idéntico, conflicto 409, cambio y baja con una clave por acción | Comparar los efectos en dos empresas y dos sedes. |
| Acceso de integración | Falta de token, clave revocada, cambio de módulo, campos privados, filtro rechazado, vendedor y permiso fiscal desactivado | Verificar los roles comerciales del cliente del piloto y el vencimiento en cola. |
| Cobros y notas de venta | Conciliación exacta de 100 ventas y control de caja cerrada | Hacer el corte de red antes y después de la respuesta con dos equipos reales. |
| Series y fiscalidad | Pruebas de concurrencia, cálculo exacto, IVA e IGTF, rechazo de escritura fiscal deshabilitada | Validar los controles y la representación del perfil de ensayo, con el emisor simulado. |
| Reportes | Proyecciones SQL y generación de diez formatos sobre la base de prueba | Confirmar los archivos en el trabajador tenant, la caducidad y la revocación durante la espera. |

## Cómo reproducir

Usar el perfil de pruebas aislado del [procedimiento](./sab-sync-qa.md). Ejecutar el generador con la ruta local al archivo oficial de referencia.

~~~bash
php scripts/integration_contract.php "$PRO95/routes/api-crud.php"
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_DRIVER=array SAB_ROUTE_INVENTORY=1 vendor/bin/phpunit --do-not-cache-result --filter test_integration_routes_are_private_and_match_the_versioned_contract tests/Unit/PublicDocumentSearchRoutesTest.php
php scripts/test_postgresql.php --skip-build -- --do-not-cache-result --filter 'TenantIntegrationRoutesTest|TenantDirectoryPostgresTest|test_production_http_routes_authentication_replay_reassignment_and_pdf|TenantMigrationOrderContractTest|test_postgresql_schema_preserves_all_columns_nullability_defaults_and_identity_contracts'
~~~

El inventario solo se escribe si se activa la variable en una copia de trabajo de ensayo. La regeneración del contrato y la matriz usa los nombres de ruta y las reglas de acceso locales. Ejecutar el script de comparación exclusivamente con la referencia auditada. Los resultados de las pruebas de contrato acreditan resolución de métodos y permisos. La prueba HTTP utiliza una empresa sintética, servicios externos interceptados, CRUD de categorías, control de credenciales, facturación, caja, reenvío, PDF e impresión. El contrato de PostgreSQL ejecuta las proyecciones, las columnas de cada clase de pago y los diez generadores de reportes.
