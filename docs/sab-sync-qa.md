# SAB y BenahiaPOS en el entorno de ensayo

Estas ramas parten de develop y conservan también los cambios locales de venta, impresión y presentación de comprobantes que se encontraron en ambos repositorios. Al integrar, comparar primero la versión de esos archivos con la rama de destino. El cliente compilado está en public/benahiapos de este worktree. La aplicación activa tiene su propio directorio.

[Resultados y alcance del CRUD](./sab-v1-revision.md)

## Instalación y recuperación

1. Preparar una empresa de QA nueva y una copia sintética de otra existente. Usar PostgreSQL temporal, perfiles de navegador aislados y adaptadores simulados para HKA, correos, cobros y QZ.
2. Verificar la restauración del respaldo. En una instalación temporal nueva, ejecutar el esquema consolidado tenant y comprobar las tablas de dispositivos, solicitudes, claves, exportaciones y reversiones junto con la columna de horas offline. La lista se detalla en esta guía. Para una empresa ya instalada se requiere un procedimiento aditivo independiente según el contrato del esquema tenant. Preservar ventas, UUID, perfil fiscal, numeración y referencias de caja.
3. Instalar SAB primero. Consultar offline-context con un cliente anterior y con el encabezado X-Benahia-Device de la PWA. Revisar el equipo en Ventas pendientes, Administrar sincronización. La vigencia se guarda en horas por empresa. La primera sincronización establece la identidad local y la sucursal. La revocación afecta a ese UUID y usuario. El acceso sigue dependiendo de las credenciales personales.
4. Actualizar la PWA en el mismo origen, incluidos puerto, hostname y protocolo. Esperar a que termine el catálogo completo antes de trabajar sin conexión. La vigencia comienza en el instante más antiguo entre la autorización verificada y los recursos obligatorios del catálogo. Los pendientes se pueden recuperar al volver a conectar.
5. El envío en lote admite hasta veinte ventas por equipo. La autorización de venta y la transacción se ejecutan por UUID mediante el servicio existente. Mantener el envío individual para el PDF diferido, la conciliación y los reintentos manuales. Si se pierde la respuesta, consultar primero el UUID, incluyendo los casos de ticket o efecto fiscal incierto.
6. Para revertir el cliente, volver a la publicación anterior en el mismo origen. Comprobar que la cola conserve sus UUID y que esté disponible la ruta individual antes de cambiar el servidor. Mantener tablas, ventas y efectos hasta completar la conciliación de las operaciones. Reconciliar las solicitudes pendientes con el documento, pago y efectos asociados.

## Acceso de integración

SAB resuelve la empresa por el dominio de la petición. La versión 1 requiere un administrador activo, su establecimiento, el módulo y el nivel de acceso de la operación. El contrato [OpenAPI](./sab-v1.openapi.json) incluye los permisos y el alcance de cada clave. La [matriz de equivalencias](./sab-v1-coverage.csv) compara cada método de la referencia con su operación local. La columna de prueba de esa matriz identifica la comprobación del registro de ruta y autorización.

### Activación controlada en QA

Preparar una base tenant sintética nueva. El orden de migración es el del repositorio y las claves foráneas se crean después de las tablas. La tabla de configuración nace con 24 horas de vigencia offline. Las siguientes creadoras forman parte del contrato PostgreSQL.

- 2026_08_17_000351_create_sellnow_devices_table.php
- 2026_08_17_000352_create_integration_requests_table.php
- 2026_08_17_000353_create_integration_keys_table.php
- 2026_08_17_000354_create_integration_exports_table.php
- 2026_08_17_000355_create_integration_transfer_reversals_table.php
- 2026_08_17_000356_create_integration_payment_reversals_table.php

Activar SAB_INTEGRATION_V1 en el entorno de ensayo, renovar la caché de configuración y reiniciar los procesos de prueba. El resto de capacidades se habilita por separado. El nombre de la credencial aparece en el ejemplo para facilitar la revocación.

```bash
php artisan integration:key "$EMPRESA_UUID" "$ADMIN_ID" --label=qa-catalogo --scope=catalogs:read --scope=categories:read --scope=categories:write --days=1
```

Guardar el secreto en un gestor privado al emitirlo. El token empieza por sab_v1_ y la tabla conserva su huella. Cada clave caduca y se vincula a la empresa, usuario y sucursal. Para revocarla usar el identificador público de la clave.

```bash
php artisan integration:key "$EMPRESA_UUID" "$ADMIN_ID" --revoke="$CLAVE_UUID"
```

Cada operación del contrato indica el alcance necesario mediante x-sab-scope. Los permisos de SAB se validan también en los reintentos. La activación de SAB_INTEGRATION_USER_TOKENS permite usar credenciales personales del administrador de forma transitoria. Conservarla deshabilitada con integraciones externas. El prefijo de API anterior y las rutas de la PWA conservan su propia autenticación.

Enviar Idempotency-Key con un UUID distinto para cada mutación. Para repetir una operación conservar método, ruta, usuario, sucursal, clave y JSON byte por byte. El servidor guarda el resultado cifrado en la conexión tenant. El código 409 requiere verificar la operación original. Ante un corte del proceso, contrastar la reserva con los efectos comerciales registrados antes de autorizar un nuevo intento.

Para editar una categoría o marca usar PUT con el identificador en la ruta y un cuerpo que incluya solo name. El controlador preserva la referencia de la imagen existente. Para actualizar un producto incluir el mismo id en el cuerpo y en la ruta. Los reportes aceptan fechas de inicio y fin con formato AAAA-MM-DD y máximo de 31 días de diferencia.

### Facturación, pagos y almacenes por v1

La llamada POST /api/v1/documents utiliza el JSON nativo de SAB en español. Requiere documents:write, acceso al listado de documentos y habilitación fiscal de ensayo. Enviar numero_documento con el valor literal # y la serie habilitada en la sede, incluida la cadena vacía cuando SAB la autorice. SAB obtiene el vendedor y el correlativo. El ejemplo de integración ejecutable es la factura de SellnowSalePersistenceTest. Si se solicita actualizar_descripcion en una línea, la clave también necesita items:write y el permiso items.items. El valor predeterminado es falso.

Los importes se envían como cadenas decimales. SAB aplica la moneda del medio y el destino que tiene configurado. Se comprueba la cuenta de la sucursal incluso cuando se omite el destino. Una compra o nota de venta con pagos asociados devuelve 409 al intentar sustituir sus partidas. Para corregir un pago hay que utilizar la reversión autorizada del recibo con su motivo. Conservar la clave del intento hasta conciliar el resultado.

En POST /api/v1/order-notes usar prepayments para anticipos. En PUT /api/v1/order-notes/{id}, omitir prepayments y enviar additional_prepayments y previous_prepayment_count cuando existan anticipos o se agreguen otros. Si otro operador ya registró un abono, recargar el pedido tras el 409. SAB conserva la moneda y verifica el saldo con su cálculo exacto. El conteo corresponde a los anticipos registrados antes de esta modificación.

Para trasladar inventario entre dos sedes de la misma empresa, autorizar inventory:write y warehouse-{id}:write en la misma clave, sustituyendo {id} por el almacén receptor. El operador pertenece a la sede de salida. La compensación requiere ambos alcances, motivo y una clave de idempotencia propia. La sede que devuelve la mercancía aporta su serie. Si el grupo dedicado del equipo pertenece a otra sede, el servidor rechaza la compensación. Un segundo intento de compensación con una clave nueva devuelve 409.

La consulta de artículos vendidos y la exportación de artículos generales requieren reportes, acceso a artículos y acceso al listado de comprobantes. SAB vuelve a comprobar permisos al generar y descargar los archivos.

## Ensayo de rendimiento

La imagen PHP ofrece el destino opcional performance. La configuración de FPM debe dimensionarse con el consumo real de los procesos y los límites de PostgreSQL. Limitar /fpm-status a la red de diagnóstico. Validar la imagen antes de promoverla. La configuración de Redis permite asignar un servidor específico a la caché mediante REDIS_CACHE_HOST, REDIS_CACHE_PORT y REDIS_CACHE_PASSWORD. Los tiempos de reintento permanecen configurables por conexión. Configurar el tiempo de trabajo por debajo del de recuperación de la cola. Las operaciones críticas usan PostgreSQL.

Para repetir el ensayo de catálogo en el entorno PostgreSQL descartable, usar la imagen de pruebas del repositorio y el perfil de OPcache CLI. Este perfil se usa con el árbol inmóvil durante toda la prueba.

    SAB_TEST_CLI_PROFILE=:/var/www/sab/docker/benchmark php scripts/test_postgresql.php --skip-build -- --do-not-cache-result --filter 'test_pos_catalog_p95_matches_the_postgresql_tenancy2_reference'

Anotar ambos percentiles 95 y los presupuestos del repositorio. El ensayo usa 30 muestras de catálogo por volumen mediante el servidor PHP de prueba. El piloto de 20 y 30 usuarios requiere un entorno independiente con FPM, sesiones reales de prueba, Redis, trabajadores y dos empresas. Conciliar las cajas y el stock al terminar cada ronda.

## Integración de ambos repositorios

Las fuentes de partida son develop en SAB y en BenahiaPOS. Se incorporaron selectivamente los cambios locales de venta e impresión para preparar la línea base. En el POS se conservó la selección de la base IndexedDB para las instalaciones locales de PostgreSQL y el arranque del trabajador de tickets. El protocolo de ventas usa los UUID existentes.

### Área cubierta y pruebas necesarias para el piloto

| Paquete | Recursos incluidos en la versión 1 | Trabajo que requiere validación adicional |
| --- | --- | --- |
| C1 | Sucursales, series, almacenes, vendedores y bancos | Etiquetas e imágenes de la empresa bajo administración local. Renombrar y activar solo vendedores de la sede. |
| C2 | Categorías, marcas, transporte, gastos, ingresos y métodos de cobro | Probar referencias activas antes de borrar. El HKA y la clasificación de cobro proceden del servicio local. |
| C3 | Proyecciones, existencias, destinos, caja y catálogos de Venezuela | Fechas y filtros explícitos. El ajuste de caja admite únicamente available_cash_report_seller. |
| C4 | Compras, notas, cotizaciones, pedidos y pagos | Bloqueo del documento padre, reversión motivada y evidencia cifrada. |
| C5 | Ingresos, egresos, devolución y traslado compensatorio | Los ingresos existentes tienen anulación trazable. Las devoluciones requieren un almacén inequívoco. El traslado admite series y rechaza el reparto ambiguo de lotes. |
| C6 | Diez exportaciones privadas y bandeja del titular | Simular revocación del permiso durante la espera y el reintento tras reiniciar el worker. |
| C7 | Planes comerciales, suscriptores, pedidos, recibos, cobro, rechazo y notificaciones | Confirmar monto exacto, estado y documento asociado. Requiere módulo comercial y correo verificado. |
| C8 | Facturas, notas de crédito y débito, controles, retenciones, consultas y envío HKA | Probar con adaptador simulado. SAB determina el modo y la editabilidad del documento. |

Ejecutar cada operación con un administrador autorizado, un vendedor de otra sucursal, un usuario sin el módulo y dos empresas con identificadores coincidentes. Para cada mutación comparar saldos, movimientos, contadores y documentos contra el flujo web del mismo commit. Los casos técnicos de rutas validan el registro y el orden de los permisos. La evidencia de negocio exige PostgreSQL, credenciales de ensayo y respuestas de los controladores de dominio.

### Ejemplos de integración

En estos ejemplos, EMPRESA contiene el origen HTTPS de la empresa sintética sin barra final. La variable TOKEN se obtiene desde el gestor de secretos del entorno.

```bash
curl --fail-with-body -H "Authorization: Bearer $TOKEN" "$EMPRESA/api/v1/catalogs/unit-types?limit=10"
curl --fail-with-body -H "Authorization: Bearer $TOKEN" -H "Idempotency-Key: $UUID" \
    -H 'Content-Type: application/json' -d '{"name":"Repuestos de mostrador"}' "$EMPRESA/api/v1/categories"
```

Una página devuelve success, data y pagination. Conservar el cursor junto a la ruta y sus filtros. El límite por página es de 100 filas. Las operaciones de escritura reciben un objeto JSON con Idempotency-Key. Los importes y tasas se envían como cadenas, por ejemplo "935.4819". El cálculo utiliza los decimales exactos de SAB. Ante un 409 con resultado pendiente de conciliación, localizar primero el efecto comercial original. Un 401 exige una credencial vigente y un 403 exige revisar sucursal, módulo, nivel y alcance. El servidor identifica errores de validación con 422 y regula el volumen mediante 429.

### Exportaciones y operaciones externas

- Preparar una conexión de cola asíncrona, por ejemplo QUEUE_CONNECTION=database con la tabla jobs en la base central y el trabajador de integration-reports en servicio. La API responde 503 si el controlador es sync o null. SAB_INTEGRATION_EXPORTS habilita la cola integration-reports y la bandeja por credencial. Enviar POST /api/v1/reports/documents/export con {"date_start":"2026-01-01","date_end":"2026-01-31"}. El estado 202 entrega el UUID de seguimiento. El intervalo admite 31 días de diferencia como máximo y hasta tres trabajos pendientes por actor y clave.
- Consultar GET /api/v1/download-tray/{uuid}. Descargar por GET /api/v1/download-tray/{uuid}/download con el mismo actor y clave, permiso del reporte y alcance de lectura sobre la bandeja. El archivo privado caduca a las 24 horas. La tarea horaria tenancy:run integration:prune-exports lo depura. El ZIP recoge hasta 100 PDFs existentes y señala los faltantes en su índice. Los CSV admiten hasta 100.000 registros.
- Usar el trabajador con contexto tenant y la cola integration-reports. El límite del trabajo es 180 segundos. Configurar retry_after por encima del timeout. Un estado vencido se informa mediante 410. Para un trabajo fallido revisar la bandeja y las trazas, corregir la causa y enviar un nuevo UUID.
- SAB_INTEGRATION_SUBSCRIPTIONS habilita las suscripciones comerciales. Los importes pagados deben igualar la orden. SAB_INTEGRATION_NOTIFICATIONS autoriza mensajes. SAB_INTEGRATION_FISCAL habilita las mutaciones de comprobantes y los cobros que generan documento. En QA usar correo en memoria, cola aislada y respuestas simuladas de HKA. Mantener todas las opciones desactivadas en las empresas reales hasta validar el piloto.
- Si un lote de recordatorios responde 409 con DELIVERY_UNCERTAIN, conservar el resultado asociado a la clave. Revisar la entrega de la orden uncertain en el proveedor y conciliar el contador local. La lista sent identifica los envíos ya procesados y pending identifica las órdenes que aún no se intentaron. Enviar únicamente estas últimas con una clave nueva.
- Para interrumpir el acceso externo revocar la clave o desactivar SAB_INTEGRATION_V1 y renovar la configuración de los procesos. Conciliar solicitudes con reserva pendiente y conservar la evidencia de cobros, transferencias y efectos fiscales.



Para comprobar lotes, guardar dos ventas offline en el cliente, recuperar la conexión, interrumpir la respuesta y revisar en SAB los UUID de ambas operaciones. Verificar que cada operación produzca un comprobante, sus cobros y sus movimientos de stock exactos. Conservar una evidencia de la caja antes y después. Ejecutar en empresa temporal con integraciones simuladas.

### Persistencia y operación

La clave de repetición se vincula al usuario, la sucursal, el método, la ruta y el cuerpo en PostgreSQL. En un error de proceso con estado desconocido, el registro queda pendiente para su conciliación. El reenvío usa el permiso vigente y comprueba de nuevo la huella. El administrador debe definir la retención de respuestas cifradas antes de habilitar integraciones permanentes.

El catálogo compara el resultado completo que prepara SAB para la sucursal y transmite cambios y bajas. Esto ahorra transferencia en catálogos estables. El costo en el servidor incluye preparar todas las filas. Comparar bytes, CPU y tiempos del primer arranque y de la sincronización posterior antes del piloto. Los clientes con más de 10.000 versiones recuperan la colección completa.

El contexto y la vigencia son controles de la PWA. Los clientes históricos siguen usando sus rutas de venta individuales. El UUID de IndexedDB identifica al equipo y la sesión autenticada otorga permisos. Un navegador desconectado conoce la revocación al volver a conectarse. La identificación de un dispositivo por UUID permite registrar una instalación nueva con otra identidad local. El enrolamiento obligatorio con credenciales de equipo y conciliación administrativa entre usuarios requiere una etapa adicional.

## Resultados del ensayo aislado

SAB parte de develop en 4519a5028 y BenahiaPOS de develop en e049e45. La comparación del POS incluye el trabajo local anterior de facturación e impresión. Se usaron datos desechables. La prueba de paridad histórica recuperó la plantilla de referencia desde Git en un directorio de ensayo. Para copiar la compilación al worktree de SAB se adaptó temporalmente el destino del script de integración a las ramas aisladas.

| Comprobación | Resultado observado |
| --- | --- |
| SAB con PostgreSQL temporal | 143 pruebas y 3.819 aserciones en la ejecución amplia. Tras ajustes de autenticación y lotes se repitió la selección de 43 pruebas con 707 aserciones. Las baterías se solapan. |
| BenahiaPOS | 96 pruebas unitarias, 10 de interfaz de facturación y 5 de almacenamiento y operación sin conexión aprobadas. |
| Impresión | 5 pruebas JS de SAB aprobadas. QZ simulado con seis mediciones de referencia y seis del candidato. La mediana desde la confirmación hasta la orden pasó de 682,5 a 526,5 ms. Las doce impresiones usaron el PDF incluido. |
| Compilación | Verificaciones de fuentes y distribución aprobadas. Los 175 archivos de dist coinciden byte a byte con sus destinos en public/benahiapos. |
| CRUD y POS en PostgreSQL | 117 pruebas aprobadas, incluida la conciliación de cien ventas y sus reintentos. Ver [detalle del alcance y rendimiento](./sab-v1-revision.md). |
| Contrato | 272 operaciones v1 y 6 de sincronización. El recuento incluye métodos distintos sobre una misma ruta. Las pruebas de registro, permisos y reintentos cubren una parte de las combinaciones de negocio. |

### Criterios pendientes para integrar

1. En el piloto, comparar el efecto de cada acción con SAB en dos empresas y dos sucursales. Incluir usuarios con permisos insuficientes, solicitudes concurrentes y recuperación después de perder la respuesta.
2. Ensayar el registro obligatorio por equipo, la recuperación de ventas pendientes entre operadores y el panel central. Probar desconexión durante un lote, cambio de fecha, vencimiento y revocación. Conciliar UUID, caja, inventario y comprobantes.
3. Usar la [hora de carga aislada](#carga-mixta-con-30-usuarios) como referencia para las rondas de 20 y 30 usuarios en preproducción. Medir RAM privada por proceso y edad de las colas. Probar la caída y recuperación de Redis y de los trabajadores. Verificar las rutas por dominio antes de activar su caché.
4. Contrastar con los contratos venezolanos los resultados impresos en la sucursal y los documentos del proveedor fiscal de ensayo. Validar el formato, las series, el perfil, los impuestos y la conciliación de suscripciones. Conservar la respuesta del proveedor y comprobar el UUID antes de reintentar.
5. Habilitar el piloto por empresa cuando pasen los controles anteriores. Repetir el procedimiento de recuperación de la sección inicial con una venta a medio sincronizar.

## Matriz de aceptación de los dos planes

Cada fila conserva el criterio original. La última columna indica la comprobación necesaria para cerrar el caso completo. Las pruebas automáticas de la sección anterior cubren partes de estos escenarios.

| Caso | Escenario | Criterio de aceptación | Pendiente de comprobar |
| --- | --- | --- | --- |
| S-01 | Versión cliente anterior con servidor nuevo | Endpoints existentes funcionan, pendientes se preservan | Actualizar una instalación antigua con pedidos en cola. |
| S-02 | Venta offline, cierre/recarga navegador y reconexión | Se conserva UUID, recibo provisional y campos capturados; servidor confirma una vez | Confrontar el ticket original con la venta que recibe SAB. |
| S-03 | 100 notas y pérdida de respuesta | Cinco lotes de veinte con segundo envío completo. Comprobación de stock, caja, pagos, series y UUID | Verificar además una desconexión física durante la transmisión desde el navegador. |
| S-04 | Mismo UUID, contenido alterado | 409, documento original intacto | Verificar la respuesta de conflicto en ambas versiones del cliente. |
| S-05 | Caja original cerrada o inexistente | needs_attention, no cobro duplicado; reasignación permitida con actor/razón | Conciliar la caja de origen y la de destino. |
| S-06 | Cambio tasa, precio, descuento, impuestos | Preserva importes del cobro/fecha; discrepancia visible, sin ajuste silencioso | Cotejar los snapshots venezolanos de importes, tasa e impuestos. |
| S-07 | Tenant A/B, usuario A/B, sede diferente | No acceso cruzado ni reintento fuera alcance, probar IDs iguales | Repetir con IDs coincidentes en dos bases tenant. |
| S-08 | Token vencido/revocado y rotación | Bloquea nuevas operaciones no autorizadas; recupera pendientes con identidad legítima | Rotar el token durante un lote y recuperar el pendiente. |
| S-09 | Snapshot parcial/obsoleto, delta con eliminación | No catálogo incompleto, tombstone y fallback; ventas previas persistentes | Comparar el estado final con la descarga íntegra de la misma sucursal. |
| S-10 | PDF/HKA/impresión inciertos o fallidos tras commit | Consulta y recupera efecto, no reemite/duplica venta | Ejecutar con proveedor fiscal de pruebas y QZ físico. |
| S-11 | Panel, filtro, reintento, exportación | Estado y autorización correctos con trazabilidad | Completar filtros, exportación y trazabilidad en el panel. |
| S-12 | Update PWA y dos pestañas, logout/login de otro usuario | No se borra outbox ni se envía con actor distinto | Comprobar en dos pestañas con usuarios alternos. |
| C-01 | Rutas de la referencia, tradicionales y candidatas | 249 métodos clasificados y registro de las 272 operaciones v1 validado en dos dominios sintéticos | Cotejar por separado los proveedores dinámicos de cada módulo del piloto. |
| C-02 | Autenticación, niveles, vendedor, credencial revocada y sucursal | Prueba HTTP de rechazo, proyección segura y permisos consultados en el reintento | Probar administradores con identificadores iguales en bases diferentes y licencia bloqueada. |
| C-03 | Categorías por HTTP y accesos de los catálogos | Alta, lectura, cambio de nombre, baja y repetición idempotente en PostgreSQL. El cursor rechaza cambio de recurso | Verificar catálogos con referencias activas y escrituras simultáneas. |
| C-04 | Usuarios, series, almacenes, bancos | Respeta licencia, correlativo, restricciones por sucursal y referencias | Completar operaciones de configuración por sucursal. |
| C-05 | Idempotency-Key, conflicto de actualización, retry concurrente | Sin duplicación ni pérdida de actualización; transacción rollback al fallo | Forzar concurrencia y corte entre el efecto y el registro de respuesta. |
| C-06 | Compra/nota de venta/cotización/cobros/ND/NC | Validar saldo, stock y contabilidad con servicios reales en datos sintéticos | Conciliar cada operación del piloto con el libro, los pagos, inventario y saldos. |
| C-07 | Kardex, stock, transferencias, devoluciones, peso | Cantidad por variante/almacén y unidad fraccionaria correctas, reversión legítima | Verificar lotes y seriales con cambios concurrentes en dos almacenes. |
| C-08 | Reporte con miles de registros y cursor/cambio concurrente | Sin duplicados por orden estable; total coherente; archivo solo visible autorizado | Verificar recuperación del trabajador, descarga y expiración con dos empresas. |
| C-09 | Payload inválido/excesivo, filtros SQL, archivo malicioso | Sin inyección, secretos ni path traversal; 422/429 y logs seguros | Validar cada esquema, filtro y límite antes de abrir el acceso. |
| C-10 | Suscripciones y perfil fiscal | No modificar planes globales, no cobrar/enviar ni emitir fiscal real; reglas locales | Probar cobros simulados y emisión en el perfil fiscal de ensayo. |
| C-11 | OpenAPI y contratos | Pruebas respuesta/estatus/esquema; documentación de permisos y errores | Verificar con los consumidores los esquemas de formularios nativos y de error por método. |
| C-12 | Combinación con jobs/panel/rollback | Worker interrumpido, descarga/retry y versión anterior sin pérdida | Reiniciar los trabajadores y restaurar la versión anterior en QA. |

### Carga mixta con 30 usuarios

El piloto `sab-pgtest-f907af460a9e` terminó correctamente. Cada empresa tuvo su propio dominio, base PostgreSQL 19, 10.000 documentos sintéticos y 15 usuarios autenticados con pausas entre operaciones. Dos usuarios por empresa vendieron en cajas distintas. Los demás consultaron catálogo, Sync, existencias, empresa e informes o exportaron datos. Hubo ventas individuales, búsquedas, existencias, informes y consultas Sync en cada uno de los 60 minutos de ambas empresas. Los accesos cruzados de control recibieron 401.

FastCGI local con PHP 8.2, OPcache, un pool dinámico de seis hijos, dos trabajadores de exportación y tres Redis 7 aislados para caché, sesiones y trabajos. El contenedor PHP tuvo dos CPU y 1.536 MiB. Se mide hasta recibir la respuesta completa, con arranque y espera de FPM. El reloj monotónico cubrió 3.600,03 y 3.600,11 segundos, incluido el cierre de operaciones en curso.

| Indicador | Empresa A | Empresa B |
| --- | ---: | ---: |
| Peticiones medidas / errores | 4.353 / 0 | 4.375 / 0 |
| Ventas individuales / ventas por lotes | 139 / 365 | 143 / 365 |
| Confirmación individual p50 / p95 / p99 en ms | 646 / 1.139 / 1.493 | 645 / 1.415 / 1.772 |
| Desde el envío hasta disponer del PDF p95 en ms | 1.723 | 2.088 |
| Catálogo POS / catálogo Sync p95 en ms | 479 / 371 | 460 / 401 |
| Existencias / reporte de ventas p95 en ms | 401 / 545 | 408 / 531 |
| Exportaciones descargadas y verificadas por SHA-256 | 54 | 55 |
| Solicitud hasta descarga de 10.000 filas p95 en ms | 2.707 | 3.019 |
| Cobros / IVA en Bs. | 116.928 / 16.128 | 117.856 / 16.256 |
| Stock inicial / final en unidades | 50.000 / 48.992 | 50.000 / 48.984 |

Las 282 confirmaciones individuales quedaron por debajo del objetivo de 2 s. La disponibilidad del PDF incluye el sondeo posterior. Cada empresa procesó 11 lotes de 5, 11 de 10 y 10 de 20, con repetición íntegra de cada lote. El p95 por petición de 20 fue de 18,67 y 15,39 s. Los lotes incluyen la generación ordinaria del PDF y la venta interactiva lo difiere. La diferencia de tiempos incluye ese trabajo. Las 1.012 notas de venta de tipo 80 conciliaron con caja, pagos, movimientos de almacén y existencias. Cada nota cobró 232 Bs. por dos unidades con base de 200 e IVA de 32. Se mantuvieron los 20.000 documentos iniciales.

FPM alcanzó seis procesos activos y registró cuatro llegadas al límite del pool. La cola llegó a cuatro conexiones, con espera en dos de 719 muestras. El pico de memoria del contenedor PHP fue 655,6 MiB, sin swap ni muertes por falta de memoria. PostgreSQL registró hasta 19 conexiones de 100 y dos muestras con espera de bloqueo, sin interbloqueos. Redis registró cero expulsiones y cero conexiones rechazadas. Las 109 exportaciones terminaron y la conciliación dio cero trabajos de exportación pendientes.

**Tiempos de BenahiaPOS.** La repetición aislada del catálogo dio p95 de 210,26 ms con 1.000 documentos y 222,68 ms con 10.000, con 28 consultas como máximo y la misma huella de respuesta. La [referencia aislada](./sab-v1-revision.md) con 10.000 es 239,18 ms y el presupuesto es 370,90 ms. La carga mixta incluye competencia por FPM y por la base. Falta una hora equivalente de la versión anterior para comparar la variación de p95 bajo esa mezcla.

Con Chromium y QZ simulado durante la carga, seis tickets de 58 mm y seis de 80 mm usaron el PDF incluido. Las medianas desde confirmación hasta orden QZ fueron 380 y 385 ms. Desde PDF disponible hasta orden fueron 29 y 43,5 ms. Los doce casos evitaron la descarga adicional. La referencia de 58 mm era 526,5 y 89,5 ms, respectivamente. Son pruebas independientes de navegador con respuestas simuladas. La impresión física y la emisión fiscal externa quedan fuera del ensayo.

**Reproducción.** Usar el ejecutor de PostgreSQL desechable del repositorio. Requiere Docker Compose con la imagen local fijada en `docker/benchmark/pilot.yml` y Python 3 en la imagen de pruebas. El ejecutor crea una red interna y descarta sus datos al terminar.

~~~bash
docker pull redis:7-alpine@sha256:e7723ff73d963f5cc6d9c4643ea3d989527a402a319239054e9472a7fb9219a2
php scripts/test_postgresql.php --pilot-seconds=3600
~~~

Para una prueba breve usar `--pilot-seconds=65`. El JSON por empresa queda en `informes/evidencias/postgresql_19_implementacion/resultados/<ejecución>-pilot.json`, bajo `cases.10000.pilot`. Consultar `duration_seconds` para la duración y `windows` para la actividad por minuto. El archivo homónimo sin el sufijo `-pilot` registra la huella de fuentes, el código de salida y la limpieza. El SHA-256 del resultado de la hora fue `aacab02588df2536c7efd65da2253fa11d7fe138b451d060b872badc242b0fac`.

Al cierre se cotejaron por SQL el UUID, la nota, el cobro, la caja y el detalle. Después de la hora se automatizó el cruce, se validó la identidad de cada confirmación y se reforzó la comprobación de contenidos y minutos activos. El informe de la hora corresponde al generador previo a estas aserciones adicionales. Se verificaron los 60 intervalos de ambas empresas sobre sus muestras originales. La repetición de 65 segundos `sab-pgtest-97ddf4444667` ejecutó los controles reforzados sobre 162 peticiones y 16 notas conciliadas, con cero errores.

La selección de contratos SAB `sab-pgtest-f7b996290b51` pasó 47 pruebas y 8.439 aserciones. Incluye IGTF, precisión, aislamiento, permisos, repetición de 100 ventas, recuperación de PDF y caja. El catálogo aislado `sab-pgtest-405c2c66b535` pasó sus 26 aserciones. Los cuatro ejecutores terminaron con las fuentes estables y la limpieza confirmada.

### Plan de rendimiento y dependencias

| Orden | Cambio | Evidencia para avanzar |
| --- | --- | --- |
| 0 | Comparar develop y el candidato con los cambios locales de impresión, el mismo dataset y recursos de CPU y memoria | Conservar tiempos de venta, arranque, catálogo y orden QZ junto con errores y bytes. |
| 1 | Activar el perfil de OPcache solo en ensayo | Confirmar aciertos, memoria libre, reinicio y lectura del código actualizado en FPM. |
| 2 | Dimensionar FPM con memoria real de cada proceso | Verificar espera, límite de procesos, reinicios, consumo del contenedor y p95 con 30 sesiones. |
| 3 | Inventariar las rutas dependientes del dominio, permisos y middleware | Comparar métodos, nombres y destinos en dos empresas y en el dominio central después de reiniciar el trabajador. |
| 4 | Aislar Redis para caché, sesiones y trabajos y ensayar la recuperación | Comprobar prefijos, expiraciones, revocación, reinicios e indisponibilidad por conexión. |
| 5 | Migrar por tipo de tarea tras medir duración y tiempo de reintento | Vaciar progresivamente la cola anterior, simular caída durante el trabajo y verificar un solo efecto por operación. |
| 6 | Repetir la carga conjunta y la reversión del piloto | Obtener los tiempos exigidos, cuadrar ventas, stock y caja, y verificar que sobreviven los pendientes. |

Preparar en paralelo el catálogo y los permisos de C1 a C3. Para las escrituras C4 y C5 se requiere verificar autorización, repetición y aislamiento en los flujos de dominio. C6 depende de la prueba de recuperación de la cola. C7 y C8 requieren perfiles comerciales y fiscales de ensayo. El piloto reúne la validación de los paquetes y el ensayo de carga.

El [cierre de rendimiento del CRUD v1](./sab-v1-revision.md) incluye la repetición con comprobación de contenido por muestra y los registros de latencia con 10.000 documentos.

## Mediciones del catálogo

La consulta de la página POS prepara en conjunto la marca, la categoría y la disponibilidad del almacén de la sucursal para productos y variantes. El modelo de SAB resuelve el almacén con el usuario autenticado. Se conservan el cálculo de precio y los campos de la respuesta. El ensayo corresponde a la ruta web del catálogo POS. El tiempo de preparación del catálogo incremental de Sync requiere una medición propia.

| Documentos | p95 inicial con OPcache (ms) | Tras precarga (ms) | Repetición (ms) | Presupuesto (ms) |
| --- | --- | --- | --- | --- |
| 1000 | 348,10 | 340,49 | 282,21 | 510,17 |
| 10000 | 419,73 | 356,16 | 426,90 | 370,90 |

La primera prueba de aceptación HTTP tras la precarga se interrumpió al ejecutar el contrato de Vue por faltar vue-template-compiler. Se copiaron al directorio de trabajo las dependencias locales del proyecto y se repitió el ensayo completo. La prueba recorre las rutas del kernel con PostgreSQL temporal, el catálogo de productos y variantes, la representación de precios exactos en JavaScript y los cobros con IGTF y vuelto.

En la repetición pasaron los dos casos funcionales y falló la comprobación de rendimiento. Con 10.000 documentos se superó el límite en la segunda medición tras la precarga. La medición aislada siguiente dio 426,87 ms. El perfil de la petición más lenta señaló el arranque de proveedores de Laravel.

También pasaron 60 pruebas fiscales, de caja y de concurrencia con 707 aserciones. Se usaron los contratos locales de HKA y los casos de pagos parciales y notas. La prueba de sincronización del cobro mixto usa tasa 935,4819, efectivo de Bs. 935,48 y USD 1,03. El resultado esperado es Bs. 1.899,02 con saldo cero y la misma venta tras el reintento. La comprobación física de papel de 58 y 80 mm se realiza en sucursal.


### Índices de rutas por petición

Laravel agenda una reconstrucción de índices de nombre y controlador por proveedor de rutas. SAB agrupa esas solicitudes hasta la primera consulta de cada índice o la selección de la ruta. La colección pertenece a la instancia del router HTTP. El registro por dominio se sigue ejecutando después de identificar a la empresa. La consola y las colecciones compiladas usan el comportamiento de Laravel.

| Documentos | p95 ronda 1 (ms) | Ronda 2 | Ronda 3 | Límite original |
| --- | --- | --- | --- | --- |
| 1000 | 246,76 | 262,93 | 261,63 | 510,17 |
| 10000 | 225,53 | 259,95 | 235,92 | 370,90 |

Cada ronda usa 3 solicitudes de calentamiento y 30 muestras por volumen. Las tres rondas pasaron y conservaron el mismo SHA-256 de respuesta. Se comprobó el registro central y dos dominios alternos con la búsqueda pública activada y desactivada, así como la consulta por nombre y acción y la identificación tenant. Las rutas dinámicas por empresa siguen impidiendo generar una caché global de rutas. La reversión de la optimización consiste en retirar la extensión del router en AppServiceProvider.
