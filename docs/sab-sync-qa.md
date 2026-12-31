# SAB y BenahiaPOS en el entorno de ensayo

Estas ramas parten de develop y conservan también los cambios locales de venta, impresión y presentación de comprobantes que se encontraron en ambos repositorios. Al integrar, comparar primero la versión de esos archivos con la rama de destino. El cliente compilado está en public/benahiapos de este worktree. La aplicación activa tiene su propio directorio.

## Instalación y recuperación

1. Preparar una empresa de QA nueva y una copia sintética de otra existente. Usar PostgreSQL temporal, perfiles de navegador aislados y adaptadores simulados para HKA, correos, cobros y QZ.
2. Verificar la restauración del respaldo. Aplicar en cada base tenant las dos migraciones de diciembre de 2026 para dispositivos y solicitudes de integración. Conservar las filas de sellnow_sales. Revisar que las empresas con sucursales tengan establecimiento asignado.
3. Instalar SAB primero. Consultar offline-context con un cliente anterior y con el encabezado X-Benahia-Device de la PWA. Revisar el equipo en Ventas pendientes, Administrar sincronización. La vigencia se guarda en horas por empresa. La primera sincronización establece la identidad local y la sucursal. La revocación afecta a ese UUID y usuario. El acceso sigue dependiendo de las credenciales personales.
4. Actualizar la PWA en el mismo origen, incluidos puerto, hostname y protocolo. Esperar a que termine el catálogo completo antes de trabajar sin conexión. La vigencia comienza en el instante más antiguo entre la autorización verificada y los recursos obligatorios del catálogo. Los pendientes se pueden recuperar al volver a conectar.
5. El envío en lote admite hasta veinte ventas por equipo. La autorización de venta y la transacción se ejecutan por UUID mediante el servicio existente. Mantener el envío individual para el PDF diferido, la conciliación y los reintentos manuales. Si se pierde la respuesta, consultar primero el UUID, incluyendo los casos de ticket o efecto fiscal incierto.
6. Para revertir el cliente, volver a la publicación anterior en el mismo origen. Comprobar que la cola conserve sus UUID y que esté disponible la ruta individual antes de cambiar el servidor. Mantener tablas, ventas y efectos hasta completar la conciliación de las operaciones. Reconciliar las solicitudes pendientes con el documento, pago y efectos asociados.

## Acceso de integración

SAB identifica la empresa por hostname. Las operaciones de v1 requieren un administrador con Bearer de la empresa y el permiso del módulo y nivel especificados en el contrato. El esquema OpenAPI adjunto enumera métodos y permisos. Los datos de cada operación provienen de los controladores y solicitudes vigentes de SAB.

Enviar Idempotency-Key con un UUID distinto para cada mutación. Para repetir una operación conservar método, ruta, usuario, sucursal, clave y JSON byte por byte. El servidor guarda el resultado cifrado en la conexión tenant. El código 409 requiere verificar la operación original. Ante un corte del proceso, contrastar la reserva con los efectos comerciales registrados antes de autorizar un nuevo intento.

Para editar una categoría o marca usar PUT con el identificador en la ruta y un cuerpo que incluya solo name. El controlador preserva la referencia de la imagen existente. Para actualizar un producto incluir el mismo id en el cuerpo y en la ruta. Los reportes aceptan fechas de inicio y fin con formato AAAA-MM-DD y máximo de 31 días de diferencia.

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
| C1 | Consulta de empresa, series, medios de pago | Sucursales, almacenes, roles, logos y cuentas bancarias |
| C2 | Listado, lectura, alta, edición y baja de marcas y categorías | Revisar referencias activas, concurrencia y límites del plan en dos empresas |
| C3 | Búsqueda de clientes, catálogo, precios y existencias por el servicio de SAB | Probar listas extensas, variantes y concurrencia de catálogo y tasa |
| C4 | Lectura de compras, cotizaciones, notas de venta y creación de cotizaciones | Transiciones de pedidos, crédito y anulaciones con permisos cruzados |
| C5 | Caja, previsualización del cierre y cobros de documentos | Conciliación de ingresos, gastos, devoluciones y transferencias |
| C6 | Consultas de reportes de documentos, productos y cotizaciones | Exportación asíncrona privada, expiración y pruebas de carga |
| C7 | Consulta y registro de planes y pagos de suscripciones comerciales | Activaciones, reversiones y notificaciones. Probar con emisión y cobros simulados |
| C8 | Retenciones, lectura de pagos y consulta HKA mediante servicios vigentes | Confirmar alcance de notas y emisiones por integración en ambiente simulado |

Ejecutar cada operación con un administrador autorizado, un vendedor de otra sucursal, un usuario sin el módulo y dos empresas con identificadores coincidentes. Para cada mutación comparar saldos, movimientos, contadores y documentos contra el flujo web del mismo commit. Los casos técnicos de rutas validan el registro y el orden de los permisos. La evidencia de negocio exige PostgreSQL, credenciales de ensayo y respuestas de los controladores de dominio.

### Ejemplos

Para la empresa sintética de QA, consultar GET /api/v1/categories con la cabecera Authorization del administrador. Probar después un POST JSON con un nombre de categoría de prueba y el encabezado Idempotency-Key con un UUID nuevo. Repetir la petición exacta y comprobar el mismo resultado y una sola fila en la empresa. Cambiar el nombre con la misma clave debe producir 409. Verificar la representación de la categoría en SAB y en la PWA tras actualizar el catálogo.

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
| Contrato | 37 operaciones v1 y 6 de sincronización. El recuento incluye métodos distintos sobre una misma ruta. Las pruebas de registro, permisos y reintentos cubren una parte de las combinaciones de negocio. |

### Criterios pendientes para integrar

1. Completar la matriz C1 a C8 y los ejemplos de solicitudes y respuestas de cada operación. Comparar el efecto de cada acción con SAB en dos empresas y dos sucursales. Incluir usuarios con permisos insuficientes, solicitudes concurrentes y recuperación después de perder la respuesta.
2. Ensayar el registro obligatorio por equipo, la recuperación de ventas pendientes entre operadores y el panel central. Probar desconexión durante un lote, cambio de fecha, vencimiento y revocación. Conciliar UUID, caja, inventario y comprobantes.
3. Ejecutar en preproducción la ronda de 20 y 30 usuarios durante una hora con dos empresas. Medir p95, RAM por proceso, errores y duración de las colas. Probar la caída y recuperación de Redis y de los trabajadores. Verificar las rutas por dominio antes de activar su caché.
4. Contrastar con los contratos venezolanos los resultados impresos en la sucursal y los documentos del proveedor fiscal de ensayo. Validar el formato, las series, el perfil, los impuestos y la conciliación de suscripciones. Conservar la respuesta del proveedor y comprobar el UUID antes de reintentar.
5. Habilitar el piloto por empresa cuando pasen los controles anteriores. Repetir el procedimiento de recuperación de la sección inicial con una venta a medio sincronizar.

## Matriz de aceptación de los dos planes

Cada fila conserva el criterio original. La última columna indica la comprobación necesaria para cerrar el caso completo. Las pruebas automáticas de la sección anterior cubren partes de estos escenarios.

| Caso | Escenario | Criterio de aceptación | Pendiente de comprobar |
| --- | --- | --- | --- |
| S-01 | Versión cliente anterior con servidor nuevo | Endpoints existentes funcionan, pendientes se preservan | Actualizar una instalación antigua con pedidos en cola. |
| S-02 | Venta offline, cierre/recarga navegador y reconexión | Se conserva UUID, recibo provisional y campos capturados; servidor confirma una vez | Confrontar el ticket original con la venta que recibe SAB. |
| S-03 | 100 ventas/lotes; caída y doble envío, ACK perdido | Una confirmación/cobro/stock/caja por UUID; sin pendientes huérfanos | Inyectar cortes en 5 lotes de 20 y contar los efectos por UUID. |
| S-04 | Mismo UUID, contenido alterado | 409, documento original intacto | Verificar la respuesta de conflicto en ambas versiones del cliente. |
| S-05 | Caja original cerrada o inexistente | needs_attention, no cobro duplicado; reasignación permitida con actor/razón | Conciliar la caja de origen y la de destino. |
| S-06 | Cambio tasa, precio, descuento, impuestos | Preserva importes del cobro/fecha; discrepancia visible, sin ajuste silencioso | Cotejar los snapshots venezolanos de importes, tasa e impuestos. |
| S-07 | Tenant A/B, usuario A/B, sede diferente | No acceso cruzado ni reintento fuera alcance, probar IDs iguales | Repetir con IDs coincidentes en dos bases tenant. |
| S-08 | Token vencido/revocado y rotación | Bloquea nuevas operaciones no autorizadas; recupera pendientes con identidad legítima | Rotar el token durante un lote y recuperar el pendiente. |
| S-09 | Snapshot parcial/obsoleto, delta con eliminación | No catálogo incompleto, tombstone y fallback; ventas previas persistentes | Comparar el estado final con la descarga íntegra de la misma sucursal. |
| S-10 | PDF/HKA/impresión inciertos o fallidos tras commit | Consulta y recupera efecto, no reemite/duplica venta | Ejecutar con proveedor fiscal de pruebas y QZ físico. |
| S-11 | Panel, filtro, reintento, exportación | Estado y autorización correctos con trazabilidad | Completar filtros, exportación y trazabilidad en el panel. |
| S-12 | Update PWA y dos pestañas, logout/login de otro usuario | No se borra outbox ni se envía con actor distinto | Comprobar en dos pestañas con usuarios alternos. |
| C-01 | Inventario todas las rutas upstream/legacy/candidata | Sin colisión de método+URI+dominio, nombres/bindings correctos; compat pruebas legacy | Cotejar las rutas vigentes y el contrato por dominio con cada paquete. |
| C-02 | Sin token, vendedor, admin, rol específico, empresa bloqueada, otro tenant | 401/403/404 según contrato y sin leak; tenant A/B con mismos IDs | Probar acceso HTTP y repetición tras revocar cada permiso. |
| C-03 | Crear/listar/ver/editar/deshabilitar catálogos | Validaciones, estados y filtros exactos; recurso en uso no se borra | Ensayar referencias activas, límites del plan y cambios simultáneos. |
| C-04 | Usuarios, series, almacenes, bancos | Respeta licencia, correlativo, restricciones por sucursal y referencias | Completar operaciones de configuración por sucursal. |
| C-05 | Idempotency-Key, conflicto de actualización, retry concurrente | Sin duplicación ni pérdida de actualización; transacción rollback al fallo | Forzar concurrencia y corte entre el efecto y el registro de respuesta. |
| C-06 | Compra/nota de venta/cotización/cobros/ND/NC | Validar saldo, stock y contabilidad con servicios reales en datos sintéticos | Completar las acciones y conciliar libro, pagos, inventario y saldos. |
| C-07 | Kardex, stock, transferencias, devoluciones, peso | Cantidad por variante/almacén y unidad fraccionaria correctas, reversión legítima | Verificar lotes y seriales con cambios concurrentes en dos almacenes. |
| C-08 | Reporte con miles de registros y cursor/cambio concurrente | Sin duplicados por orden estable; total coherente; archivo solo visible autorizado | Implementar archivos privados con vencimiento y descarga autorizada. |
| C-09 | Payload inválido/excesivo, filtros SQL, archivo malicioso | Sin inyección, secretos ni path traversal; 422/429 y logs seguros | Validar cada esquema, filtro y límite antes de abrir el acceso. |
| C-10 | Suscripciones y perfil fiscal | No modificar planes globales, no cobrar/enviar ni emitir fiscal real; reglas locales | Probar cobros simulados y emisión en el perfil fiscal de ensayo. |
| C-11 | OpenAPI y contratos | Pruebas respuesta/estatus/esquema; documentación de permisos y errores | Concretar campos, esquemas de error y ejemplos por método. |
| C-12 | Combinación con jobs/panel/rollback | Worker interrumpido, descarga/retry y versión anterior sin pérdida | Reiniciar los trabajadores y restaurar la versión anterior en QA. |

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
