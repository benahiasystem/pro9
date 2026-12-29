# SAB PWA · Fase 2 en Ubuntu

## Segunda verificación en develop · 27 de diciembre de 2026

La [matriz de pantallas](sab_pwa_verificacion_pantallas.csv) conserva las 660 entradas originales y los tres controles del piloto. La [matriz por módulo](sab_pwa_verificacion_modulos.csv) reúne Tenant y los 48 módulos. Los campos con sufijo `_inicial` corresponden al primer barrido. El resultado actual toma la última ejecución por vista, incluidas las repeticiones dirigidas tras corregir errores. La PWA sigue limitada al acceso y la lectura de Productos. El resto se probó en la web de SAB.

De 317 candidatas, **267 se abrieron en Chrome** con el servidor de ensayo. Las otras 50 quedan clasificadas a continuación. Las 85 entradas que requerían revisión en la primera ronda tienen evidencia o causa documentada. No quedaron respuestas 500 ni errores de navegador registrados en la última muestra de cada ruta.

| Resultado web | Cantidad | Alcance |
|---|---:|---|
| Interacción | 93 | Control o comprobación específica indicada en la matriz |
| Consulta | 171 | Contenido y al menos una petición específica con respuesta 200 |
| Vista | 3 | Solo presentación de contenido, sin operación confirmada |
| Detalle abierto | 2 | Pedidos y cotizaciones dentro de sus listas |
| Sin ruta propia | 47 | Revisadas en el código y clasificadas individualmente |
| Deshabilitada | 1 | Creación de retenciones con bloqueo previsto |

Solo se comprobó la presentación en report::tips.index, restaurant::lista, tenant.guest-register.not-verified-email.index. Los 322 auxiliares y las dos entradas sustituidas se mantienen fuera del denominador.

### Cambios y causas

- Los cinco errores 500 se volvieron a probar con categorías, artículo, pedido y líneas de ensayo. Se corrigió la cabecera compartida de tienda y restaurante, el caso sin categoría y la creación a partir de pedido. La ruta exige identificador numérico y permiso. Un pedido inexistente da 404 y un perfil sin nivel recibe 403. La lista de pedidos del cliente compara el correo completo del contacto, admite ambos formatos históricos y excluye al segundo cliente de ensayo.
- Los dos 404 eran de entorno. La búsqueda pública necesita habilitación y el servidor PHP de prueba recortaba la ruta de Mozo. Se verificaron /search, /buscar y /mozo/directo. Las siete redirecciones iniciales requerían la sesión de cliente y las cotizaciones habilitadas en tienda, el giro hotelero o una orden de autorregistro. Se corrigió el enlace de esa orden al dominio central. Las condiciones se configuraron solo en el laboratorio.
- Se repitieron las doce revisiones y el artículo que solo tenía HTTP. Element UI se sirve desde la compilación local de Vite para las vistas afectadas. Se actualizó el establecimiento activo en Vuex y la inicialización en préstamos y liquidaciones. Se ensayó Live App en navegador. Los formularios antiguos de sucursal y serie conducen al listado que contiene la operación.
- De las 58 sin ensayo se recuperaron ocho rutas con registros y contexto. El resto incluye dos detalles abiertos desde las listas, una creación de retenciones desactivada que responde 409 y 47 entradas sin navegación independiente. La columna observacion indica copia, plantilla, inclusión, sustitución o cliente externo.
- Se revisaron también las ocho referencias sin Blade localizado. Siete tienen destino comprobado en banco, configuración avanzada, cupones, caja, plantillas y tipos de cargo o descuento. El segundo retorno de ReportHotelController es inalcanzable. Al faltar el modelo y la tabla de porcentajes personalizados, se muestra el catálogo fiscal vigente de solo lectura. Las escrituras de esa función antigua devuelven 409. Recuperar la edición requiere definir su persistencia.
- Se corrigieron fechas nulas de inventario y la selección de insumos compartidos sin DISTINCT sobre columnas JSON en PostgreSQL. En Hotel se espera la tasa antes de añadir el cobro inicial, que disparaba una consulta 422 antes de la respuesta 200. No se modificó el cálculo ni se confirmó el cobro.
- En Cuenta, la hoja de autenticación importaba una fuente remota bloqueada por la política del sitio. El navegador recibía el JS y el CSS pero Vue dejaba un comentario vacío en lugar del selector. Se conservó el color local, sin importar los estilos de acceso. Se comprueban el selector y la respuesta de plan_change/tables.

### Cómo repetir en Ubuntu

Desde la raíz de develop con dependencias de Composer y npm, Docker Compose y las imágenes de docker-compose.postgresql.test.yml disponibles, Python 3 y Google Chrome en /usr/bin/google-chrome. Se usó un directorio nuevo para cada salida de Vite. La instalación del paquete de automatización puede usar la caché local.

```bash
lab=$(mktemp -d)
export NODE_PATH="$lab/node_modules" SAB_TEST_WEB_BUILD="$lab/build"
npm install --prefix "$lab" --ignore-scripts --no-audit --no-fund playwright-core@1.65.0
GOMAXPROCS=2 npm run build -- --outDir "$SAB_TEST_WEB_BUILD"
npm run build:sab-pwa -- --outDir "$lab/pwa"
node --test --test-concurrency=2 tests/js/{sab-pwa.test.mjs,tenant-*.test.cjs,hotel-*.test.cjs,order-*.test.cjs,pos-*.test.cjs}
bash tests/Browser/sab-modules.sh --regression
bash tests/Browser/sab-modules.sh --http
bash tests/Browser/sab-modules.sh 'tenant.account.configuration|hotel::rooms.checkout' 1
bash tests/Browser/sab-modules.sh '.' 2 > "$lab/vistas.jsonl"
```

El [ejecutor](../tests/Browser/sab-modules.sh) crea una red interna sin publicar puertos, oculta .env, monta el proyecto en lectura y destruye la instalación temporal al salir. La [semilla](../tests/Fixtures/PostgreSQL/sab_modules.sql) amplía exclusivamente las bases sintéticas. [PHP](../tests/Support/SabModuleHttpChecks.php) valida accesos, datos y destinos. El [recorrido en Chrome](../tests/Browser/sab-modules.cjs) toma ruta_ensayo y perfil del CSV, emite JSON por vista y devuelve error ante fallos detectados. No sobrescribe la matriz. El primer argumento filtra nombres de vistas y el segundo controla concurrencia. El barrido se ejecutó en tandas y se repitieron subconjuntos. Los complementos manuales de la matriz de módulos no se ejecutan todos con ese comando.

Pasaron las dos compilaciones, con avisos de Sass, fuentes y tamaño de paquetes en la web. Pasaron 391 pruebas Node y 60 casos PHPUnit seleccionados con 887 aserciones, contando una vez la prueba de módulos de 115 aserciones, 171 del piloto, 17 de administración, 7 contables y 577 de regresión adicional. Se repitieron las pruebas HTTP del piloto. La instalación gráfica y las capturas corresponden a la primera ronda.

### Alcance comprobado

Chrome usa sesiones sintéticas por perfil y solicitudes locales al kernel de Laravel, sin simular las respuestas de negocio. Se bloquearon recursos externos, imágenes y operaciones fuera de la lista permitida. No se evaluó la fidelidad visual completa. Las peticiones específicas excluyen servicios comunes de la cabecera. Una interacción puede consistir en abrir un diálogo, cambiar una pestaña, probar un campo o comprobar un enlace o una restricción. Una consulta 200 acredita respuesta, sin garantizar cada valor ni todas las operaciones del formulario.

Se comprobaron las nueve vistas centrales por HTTP, incluida la respuesta 503 de Marketplace desactivado y 200 al activarlo. BenahiaPOS y Mozo cargaron y consultaron configuración. Contabilidad conservó la exigencia del segundo factor. WhatsApp se probó sin credenciales y sin envíos. Quedan fuera las operaciones con terceros, dispositivos, tiempo real, ciclos completos de escritura, emisión y cobro, así como la selección dinámica de bases del piloto en un único pool PHP. No se inició la fase 3.

## Primera ronda · evidencia histórica

Los resultados y pendientes que siguen describen la primera ejecución y se conservan para comparar. Para el estado vigente, consultar la segunda verificación y los CSV.


Se instaló y abrió el piloto en Chrome 159 sobre Ubuntu 24.04.5 con dos empresas de ensayo. Funcionaron el acceso, la consulta en línea, el cierre, la reapertura y la pantalla de acceso sin red. La verificación de la web existente es parcial. De 317 pantallas candidatas, 232 mostraron contenido inicial en Chrome. Esto no certifica las operaciones de cada módulo.

Base de la prueba en Pro9, rama develop, revisión 6b949fd9e más los cambios locales del piloto. Sin despliegue, datos reales ni cambios de impresión o Windows.

## Uso y compilación

1. Con las dependencias de Pro9 instaladas, ejecutar desde la raíz `npm run build:sab-pwa`. Vite usa `vite.sab-pwa.config.js` y reemplaza exclusivamente `public/sab-pwa/`. Es una salida ignorada por Git. Repetir este paso en cada instalación o actualización. La compilación habitual queda independiente.
2. En un laboratorio aislado servir `public/` por HTTPS, con índice estático index.html para `/sab-pwa/`, tipos correctos de JS y manifest, y revalidación de index.html y sw.js. Pasar `/sab-ui/*` a Laravel conservando el host y el protocolo. Configurar sesiones de servidor y caché con bloqueos atómicos compartidos entre procesos. El controlador rechaza sesiones guardadas en cookie. No almacenar respuestas privadas en proxies.
3. Usar un perfil temporal y resolución local exclusiva hacia el laboratorio con certificado de prueba de confianza. No apuntar los nombres de ensayo al DNS público. Abrir `https://<empresa>.benahia.com/sab-pwa/` en Chrome. Instalar desde la barra del navegador o el botón disponible. La instalación y el almacenamiento pertenecen al origen de esa empresa. Cambiar de empresa puede abrir el navegador fuera de la aplicación instalada.
4. Esperar la primera carga completa con red y la activación del worker. Desconectar, recargar y comprobar el acceso local y el aviso. Restaurar la red y reintentar. Introducir una empresa inválida, después la correcta, probar una clave errónea y entrar con un usuario sintético autorizado para Productos. Buscar un código existente y otro inexistente.
5. Cerrar sesión con dos ventanas abiertas, volver a abrir desde el lanzador y comprobar que se vuelve al acceso. Repetir desconectando durante la consulta. Verificar en DevTools que Cache Storage solo contiene seis recursos públicos del piloto y que el almacenamiento local de la aplicación solo recuerda la empresa si se seleccionó esa opción.

[Acceso sin red](sab_pwa/offline.png) · [Productos sintéticos](sab_pwa/products.png)

## Límites de acceso y datos

- La empresa es obligatoria. Se normaliza una sola etiqueta de 1 a 63 caracteres ASCII alfanuméricos con guiones interiores. Se excluyen www, admin, api y mail. Desde otro origen la interfaz navega al HTTPS del tenant antes de solicitar correo y clave. El sufijo es fijo. Solo se guarda opcionalmente `sab-pwa-company`.
- Las rutas de [Laravel](../routes/sab_pwa.php) exigen tenant resuelto, host coincidente, HTTPS y X-SAB-PWA. Se comprueba Origin cuando llega. GET contexto entrega empresa y CSRF. POST login usa el guard web, comprueba cuenta, bloqueo de empresa, verificación de correo cuando aplica y permiso items.items. Hay limitación de intentos, regeneración de sesión y bloqueo de peticiones concurrentes por sesión.
- Cookie propia __Host- ligada al host y UUID, Secure, HttpOnly, SameSite Strict, sin dominio compartido. No se usa el inicio persistente de la web ni se reemplaza su cookie XSRF. Los POST verifican CSRF. Productos exige además una autorización aleatoria en memoria de la ventana, vinculada en servidor a sesión, empresa, usuario y establecimiento. Recargar exige volver a identificarse. POST logout invalida la sesión del piloto y avisa a las demás ventanas. Sin red se limpia la vista y se pierde la autorización local. La sesión remota puede seguir activa hasta expirar.
- POST productos realiza solo lectura. La búsqueda por descripción o código viaja en el cuerpo para evitar exponerla en la URL. Se comprueban permisos y almacén del establecimiento. Se muestran hasta 20 productos activos visibles asociados al almacén por página, sin servicios ni conjuntos. Se devuelve precio de catálogo con precisión configurada, sin costes, existencias ni edición. Los datos y la autenticación requieren red. Las respuestas privadas llevan no-store.
- El [worker](../resources/js/sab-pwa/worker.js) limita su alcance a /sab-pwa/. Precarga sin credenciales HTML, CSS, JS, manifest y dos iconos comprobando su integridad. Solo elimina versiones anteriores de sab-pwa-ui-. No intercepta consultas privadas. El build dejó intactos public/build, BenahiaPOS y Mozo. Se contrastaron 946 fuentes del build web existente, con 945 coincidencias y la diferencia del script añadido a package.json. Los accesos /mozo y /benahiapos devolvieron HTML 200. No se realizaron ventas ni se certificaron sus flujos internos.

## Evidencia del piloto

Se usó PostgreSQL 17.11 desechable, red Docker interna, fuentes de solo lectura, .env oculto y almacenamiento temporal. Chrome con interfaz gráfica en Xvfb, proxy TLS local en puerto 18444 y resolución a loopback. Se aceptó el diálogo nativo de instalación, se generó el lanzador .desktop y se reabrió con el identificador instalado. Se verificó modo standalone, acceso sin filas privadas y sustitución de la caché anterior al actualizar y reabrir. La instalación fue temporal y no queda instalada en el perfil habitual.

Se ensayaron empresa inválida, contraseña incorrecta (401), acceso correcto, búsqueda con y sin resultados, pérdida de conexión, reintento, recarga y cierre en dos ventanas. Se observaron seis entradas públicas, sessionStorage e IndexedDB vacíos y solo la empresa opcional en localStorage.

Dos bases sintéticas devolvieron descripciones distintas para el mismo ID en qa-sab y qa-otra. Cruzar la cookie produjo 419 y cruzar la autorización de ventana produjo 401. Tras cerrar una empresa la otra siguió respondiendo 200. Se usaron procesos PHP separados con conexiones de prueba prefijadas y el kernel Laravel. Queda por probar la selección dinámica de bases con un único pool PHP y el sistema central completo. La prueba HTTP automatizada usa además dos alias en una misma base.

## Pruebas repetibles

- `npm run build:sab-pwa` completó 8 módulos. `node --test tests/js/sab-pwa.test.mjs` pasó 3 de 3. Pasaron php -l en los ocho archivos PHP afectados y git diff --check.
- En un proyecto desechable de docker-compose.postgresql.test.yml con SAB_POSTGRES_TESTS=1, identificador y directorios temporales propios y PostgreSQL listo, pasar al servicio php las dos variables adicionales con `run --rm -e SAB_BROWSER_FIXTURE=1 -e SAB_PWA_HTTP_CHECKS=1 php` seguido del comando siguiente. El [ensayo HTTP](../tests/Support/SabPwaHttpChecks.php) comprueba también CSRF, revocación, bloqueo, filtros de almacén, visibilidad, campos, cookies y cierre. Se ejecutó un caso con 171 aserciones.

```sh
php -d memory_limit=768M vendor/bin/phpunit --do-not-cache-result tests/Unit/BrowserFreeFormFixtureTest.php
```

- En ese entorno se ejecutaron los siguientes filtros PHPUnit con 16 casos y 1686 aserciones en el primero y 28 casos y 205 en el segundo. Total incluido el ensayo HTTP, **45 casos y 2062 aserciones correctas**. Es una selección de la suite.

```sh
php -d memory_limit=768M vendor/bin/phpunit --do-not-cache-result --filter 'ExactProductPricesTest|TenantUserProviderTest|TenantRouteRegistrationContractTest|TenantConnectionBootstrapContractTest|RequireTenantAccessTest|ExactHttpAcceptanceTest'
php -d memory_limit=768M vendor/bin/phpunit --do-not-cache-result --filter 'MarketplacePostgresTest|WhatsAppDraftPricingTest|WhatsAppInvoiceSummaryPostgresTest|MultiUserAccessSecurityTest|CompanyMtcRemovalTest'
```

- JavaScript existente, 160 archivos en Node 22.13.1 Alpine sin red. Pasaron 1539 de 1545. Cinco fallos se relacionaron con la ausencia de rg o PHP y uno con igualdad profunda entre contextos JavaScript. Al repetir los cinco archivos afectados en Ubuntu con Node 22.19 pasaron los 15 casos, incluidos los seis anteriores. No se repitió la suite completa en Ubuntu.

```sh
node --test tests/js/empty-series-display.test.cjs tests/js/exact-audit-scope.test.cjs tests/js/invoice-prepayment-scope.test.cjs tests/js/qz-ticket-printing.test.cjs tests/js/tenant-lazy-loading.test.cjs
```

## Barrido inicial de la aplicación web

La [matriz de pantallas](sab_pwa_verificacion_pantallas.csv) conserva en orden las 660 filas del [inventario](sab_pwa_pantallas.csv) y añade instalación, acceso y Productos del piloto. La [matriz por módulo](sab_pwa_verificacion_modulos.csv) cubre Tenant y los 48 directorios de modules. En 15 áreas sin pantalla candidata se registraron comprobaciones complementarias. Un 401, 403 o 405 solo evidencia la respuesta de acceso o método. No se enviaron mensajes ni se ejecutaron operaciones financieras.

| Resultado inicial por pantalla web | Cantidad | Evidencia |
|---|---:|---|
| Chrome | 232 | Se observó montaje, formulario o contenido inicial |
| Revisar | 12 | Respuesta 200 con visualización dudosa o incompleta |
| Solo HTTP | 1 | ecommerce items.record respondió 200, navegador agotó el tiempo |
| Redirección | 7 | HTTP 302, destino funcional pendiente |
| Ruta no encontrada | 2 | HTTP 404 |
| Error de servidor | 5 | HTTP 500 |
| Sin ensayo | 58 | 50 sin GET vinculado y 8 sin registro o contexto requerido |
| Total | 317 | 259 probadas por HTTP, 245 con 200 y 244 examinadas en Chrome |

Se automatizaron peticiones GET con distintos perfiles de prueba y se repitieron rutas con datos adicionales. Se amplió solo el esquema central temporal para ensayar planes, pagos, servicios y MultiUser. La columna pruebas_http incluye rutas alternativas y repeticiones. http_final resume la última respuesta. Los recuentos son por pantalla, no por petición.

En navegador, sweep es el primer recorrido, fast usa recursos locales sin imágenes ni fuentes, y review, specific y extras son repeticiones dirigidas. **131 pantallas incluyen una prueba mount** con HTML real devuelto por Laravel y paquetes JS existentes, sustituyendo llamadas de fondo por respuestas 204. Solo acredita el montaje observado. JS y XHR cuentan errores observados durante una ventana corta. Un cero no certifica las llamadas posteriores. Las automatizaciones de barrido y el proxy se usaron en el laboratorio temporal. Se conservan los resultados en CSV, no un ejecutor general de navegación.

Como control estático se procesaron 898 componentes Vue con el compilador Vue 2. Compilaron 895 plantillas y tres componentes carecían de plantilla en línea. Las columnas por área solo incluyen módulos y vistas tenant. Compilar no acredita que se pueda usar la pantalla.

### Incidencias y pendientes

- Los cinco 500 corresponden a ecommerce::cart.pay, ecommerce::items.index, order::order_forms.create, restaurant::cart.detail y restaurant::items.record. Hubo valores nulos, categorías ausentes o identificadores y registros faltantes. Repetir con datos específicos antes de atribuirlos al código. Los 404 incluyen /search, /buscar y /mozo/directo entre las rutas ensayadas.
- Revisar el carrito, seguimiento, inicio y páginas informativas de comercio electrónico, préstamos bancarios, /live-app, inicio de restaurante y formularios de establecimientos y series. Hubo contenido vacío, errores JS o etiquetas sin resolver. Los 302 afectan a comercio electrónico, informes hoteleros y pagos pendientes.
- Completar registros para agradecimiento, pedido de suscripción pendiente, edición de pedido, enlace de pago, generación de orden de compra, origen de despacho, nota de documento y edición de compra. Para las otras 50 candidatas hay que identificar cómo se abren desde sus pantallas padre o rutas dinámicas.
- Fuera de las 317 quedan 322 auxiliares, 9 vistas de sistema, 2 sustituidas, 2 clientes externos y 8 referencias sin vista localizada. De estas últimas, 7 dieron 500 y una redirigió. Se separaron para evitar contar dos veces los fallos. Las operaciones internas, integraciones externas y flujos completos de negocio siguen pendientes. No se migraron ni se modificaron esos módulos.
