# Fase 4 · Migración a SAB PWA en develop

[Pruebas de transición entre módulos y descarga de recursos públicos](sab_pwa_navegacion_local.md).

La PWA abre las interfaces originales de la empresa desde la rama `develop`. Las [pantallas de referencia de la web](sab_pwa_verificacion_pantallas.csv) sirven para identificar el alcance. BenahiaPOS, su alias vendeya, Mozo y la PWA de Contabilidad conservan sus puntos de entrada.

## Estado de validación en esta PC

La [matriz por ruta](sab_pwa_fase_4_rutas.csv) reúne 246 rutas. Chrome abrió las 244 autorizadas para el empleado de ensayo. En 235 se realizó una interacción y en nueve se cotejó la vista web con la PWA. Las dos restantes devolvieron 403 al empleado y se probaron por separado con el perfil web correspondiente.

De las 49 áreas de la [matriz de módulos](sab_pwa_fase_4_modulos.csv), 28 aportaron pantallas, diez aportaron servicios auxiliares observados directamente en Chrome y once carecen de ruta propia verificada en esta sesión. El [inventario por vista](sab_pwa_fase_4_cobertura.csv) distingue sesiones centrales, portales web públicos y de clientes, aplicaciones independientes, vistas sin ruta y referencias a otras pantallas. El conjunto de rutas acredita las operaciones registradas en la columna `acciones`. Quedan operaciones por comprobar, entre ellas los envíos externos, la emisión con proveedor fiscal, los medios de pago en línea y las acciones de listas que se probaron vacías. Los ensayos utilizan datos sintéticos, directorios temporales de Vite y servicios locales en esta PC.

Los apartados siguientes recogen las ejecuciones sucesivas. Cuando una prueba se amplió, la matriz recoge su última acción confirmada. El apartado final describe la regresión y los límites vigentes.

## Instalación desde el navegador

Vite compila los archivos de la interfaz de SAB. Laravel y la base de datos se mantienen en el servidor. Una vez publicada la versión, se abre `https://<empresa>.benahia.com/sab-pwa/` en Chrome. Cuando el navegador ofrece la instalación, el botón **Instalar SAB** solicita confirmación. El acceso creado abre una ventana propia y queda asociado al origen de esa empresa.

La primera carga requiere conexión. Una vez que el navegador ha completado la instalación de la caché pública, la pantalla de acceso puede abrirse sin red. La autenticación y todas las operaciones privadas requieren conexión. En Ubuntu se instaló el paquete público en un perfil desechable de Chrome y se abrió sin red en ventana independiente. Se retiró al finalizar. El recorrido autenticado se hizo por separado contra Laravel local.

## Comprobaciones de las interfaces originales

La PWA abre la vista Blade del tenant con el menú, cabecera, componentes Vue y estilos de la web. El selector inicial de empresa y el aviso sin conexión pertenecen al piloto. Con conexión, las credenciales se introducen en la vista original de acceso de SAB. Recordar la empresa no conserva las credenciales. Las 40 entradas simplificadas del prototipo anterior se retiraron de la interfaz y de los recuentos. Las capturas antiguas de ese prototipo no acreditan equivalencia con la web.

El [seguimiento por pantalla](sab_pwa_fase_4_cobertura.csv) y la [matriz de módulos](sab_pwa_fase_4_modulos.csv) conservan el universo de revisión. En el [registro por ruta](sab_pwa_fase_4_rutas.csv), Laravel devolvió 244 vistas con protección de caché en 246 pruebas de empleado. La ficha pública de tienda y el aviso de correo sin verificar devolvieron 403 a ese perfil. Ambas respondieron en la web separada. La ficha se abrió además desde la PWA en una ventana sin autorización del empleado ni enlace a la ventana de origen.

Chrome completó las 244 rutas admitidas. En la matriz de rutas se clasifican 235 por interacción y nueve por comparación con la web. Las dos filas marcadas como acceso separado corresponden a los 403 descritos arriba. Se ensayaron por separado 24 entradas web con sus perfiles. La matriz de módulos cubre Tenant y 48 módulos. En 28 áreas se observaron rutas propias, en diez se verificaron consultas auxiliares y en 11 no se acreditó una ruta propia de PWA. Cinco entradas de pantalla corresponden a PWA independientes.

HTTP acredita la respuesta de Laravel. Montaje indica que Chrome encontró contenido, comprobó Vue o el selector de la vista independiente y revisó las respuestas al cargar. Las acciones se indican por separado. La referencia web previa distingue las pruebas históricas de las consultas observadas en esta ejecución.

Chrome 159 comparó los enlaces del menú y las hojas de estilo de Dashboard ([web](sab_pwa/web-dashboard.png) y [PWA](sab_pwa/original-dashboard.png)) y Productos ([web](sab_pwa/web-items.png) y [PWA](sab_pwa/original-items.png)). Coincidieron 110 enlaces y 32 y 37 hojas de estilo, respectivamente. Se comprobó la estructura del XLSX de Productos, se creó, modificó y eliminó una marca y se verificó que el vendedor sin permiso de Usuarios carecía del enlace y recibía 403 al entrar directamente. Hay diferencias de renderizado en las capturas. La comprobación incluye navegación, cierre y nuevo acceso, sin acreditar igualdad píxel a píxel ni la operación completa de cada módulo.

El service worker conserva el ámbito `/sab-pwa/`. La prueba local registra el worker compilado con su manifiesto de integridad. Tras abrir Productos se corta la red, se elimina la vista privada y se recarga la aplicación. Se verificó que la navegación fue respondida por el worker, que volvió el acceso y que la caché contenía solo los archivos públicos previstos en el manifiesto. Las vistas originales y las peticiones de datos siguen requiriendo conexión.

## Pruebas locales

Desde la raíz de Pro9 se necesitan dependencias de Composer y npm, Google Chrome, Xvfb, OpenSSL, unzip, pdfinfo y las imágenes locales del laboratorio PostgreSQL de Pro9.

```bash
tools=$(mktemp -d)
npm install --prefix "$tools" --ignore-scripts --no-audit --no-fund playwright-core@1.65.0
export SAB_TEST_WEB_BUILD="$tools/web-build" SAB_TEST_PWA_BUILD="$tools/pwa-build" NODE_PATH="$tools/node_modules"
npm run build:sab-pwa -- --outDir "$SAB_TEST_PWA_BUILD"
GOMAXPROCS=2 npm run build -- --outDir "$SAB_TEST_WEB_BUILD"
xvfb-run -a node tests/Browser/sab-pwa-install.cjs
bash tests/Browser/sab-modules.sh --pwa-http
SAB_HOTELS=1 SAB_CAPTURE="$tools" bash tests/Browser/sab-modules.sh --pwa >"$tools/flow.log" 2>&1
SAB_QUOTATIONS=1 bash tests/Browser/sab-modules.sh --pwa >"$tools/quotes.log" 2>&1
SAB_ITEM_CATALOGS=1 bash tests/Browser/sab-modules.sh --pwa >"$tools/extra.log" 2>&1
SAB_CATALOGS=1 bash tests/Browser/sab-modules.sh --pwa >"$tools/catalogs.log" 2>&1
SAB_POS_HISTORY=1 bash tests/Browser/sab-modules.sh --pwa >"$tools/pos.log" 2>&1
SAB_REPORTS=1 bash tests/Browser/sab-modules.sh --pwa >"$tools/reports.log" 2>&1
SAB_PEOPLE=1 bash tests/Browser/sab-modules.sh --pwa >"$tools/people.log" 2>&1
SAB_SELLER=1 bash tests/Browser/sab-modules.sh --pwa >"$tools/seller.log" 2>&1
bash tests/Browser/sab-modules.sh --pwa-pages > "$tools/pages.jsonl"
split -l 30 "$tools/pages.jsonl" "$tools/lote-"
for lote in "$tools"/lote-*; do
  SAB_SWEEP="$lote" NODE_PATH="$tools/node_modules" bash tests/Browser/sab-modules.sh --pwa > "$lote.log" 2>&1 || echo "Revisar $lote.log"
done
python3 - "$tools/pages.jsonl" >"$tools/filtros.jsonl" <<'PYFILTER'
import csv, json, sys
routes = {row['ruta'] for row in csv.DictReader(open('docs/sab_pwa_fase_4_rutas.csv'))
          if 'Filtro y limpieza por' in row['acciones']}
for line in open(sys.argv[1]):
    if json.loads(line)[0] in routes:
        print(line.strip())
PYFILTER
split -l 12 "$tools/filtros.jsonl" "$tools/filtro-"
for lote in "$tools"/filtro-*; do
  SAB_FILTERS=1 SAB_SWEEP="$lote" bash tests/Browser/sab-modules.sh --pwa > "$lote.log" 2>&1 || echo "Revisar $lote.log"
done
python3 - "$tools/pages.jsonl" > "$tools/consultas.jsonl" <<'PYQUERY'
import csv, json, sys
routes = {row['ruta'] for row in csv.DictReader(open('docs/sab_pwa_fase_4_rutas.csv'))
          if 'Consulta mediante' in row['acciones']}
routes.update(['/items/show-item-detail/2', '/item-editor-tag', '/dashboard', '/expenses', '/expenses/create', '/fixed-asset/purchases/create',
               '/purchases/create', '/purchases/edit/1', '/purchase-orders/create', '/purchase-orders/generate/1',
               '/purchase-quotations/create', '/purchase-settlements/create'])
routes.update(['/pos', '/pos/fast', '/pos/garage', '/pos?fullscreen=1', '/documents/create',
               '/documents/create_tensu', '/sale-notes/create', '/contracts/create', '/order-notes/create',
               '/order-notes/edit/1', '/quotations/edit/1'])
for line in open(sys.argv[1]):
    if json.loads(line)[0] in routes:
        print(line.strip())
PYQUERY
# Guardar el expediente después del recuento mensual para no alterar la muestra.
sed -i '/"\/documentary-procedure\/files_simplify\/create"/{h;d;}' "$tools/consultas.jsonl"
grep '"/documentary-procedure/files_simplify/create"' "$tools/pages.jsonl" >> "$tools/consultas.jsonl"
split -l 9 "$tools/consultas.jsonl" "$tools/consulta-"
for lote in "$tools"/consulta-??; do
  resumen=0
  if grep -Eq '"/account(/summary-report|/format)?"' "$lote"; then resumen=1; fi
  SAB_BROWSER_CONSIGNED=1 SAB_BROWSER_SUMMARY="$resumen" SAB_QUERY_TEST=1 SAB_SWEEP="$lote" bash tests/Browser/sab-modules.sh --pwa > "$lote.log" 2>&1 || echo "Revisar $lote.log"
done
grep -E '^\["/list-(operation-types|transfer-reason-types|units)"' "$tools/pages.jsonl" > "$tools/interruptores.jsonl"
SAB_SWITCH_TEST=1 SAB_SWEEP="$tools/interruptores.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/interruptores.log" 2>&1
grep -E '^\["/list-(settings|extras|reports)"' "$tools/pages.jsonl" > "$tools/indices.jsonl"
SAB_DIRECTORY_TEST=1 SAB_SWEEP="$tools/indices.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/indices.log" 2>&1
filter=$(python3 - <<'PY'
import csv, re
rows = csv.DictReader(open('docs/sab_pwa_verificacion_pantallas.csv'))
print('^(' + '|'.join(re.escape(r['vista']) for r in rows if r['tipo'] == 'Pantalla' and
    (r['perfil'] in ('guest','client') or r['vista'] in ('ecommerce::items.record','tenant.guest-register.not-verified-email.index'))) + ')$')
PY
)
bash tests/Browser/sab-modules.sh "$filter" 1 >"$tools/portal.log" 2>&1
python3 tests/Browser/sab-pwa-coverage.py --pages "$tools/pages.jsonl" --chrome "$tools"/lote-*.log "$tools"/filtro-*.log "$tools"/consulta-*.log "$tools/interruptores.log" "$tools/indices.log" --reports "$tools/reports.log" --quotations "$tools/quotes.log" --pos-history "$tools/pos.log" --catalogs "$tools/catalogs.log" --item-catalogs "$tools/extra.log" --people "$tools/people.log" --seller "$tools/seller.log" --flow "$tools/flow.log" --web "$tools/portal.log"
node --test --test-concurrency=2 tests/js/{pos-*,cash-*,*quotation*,*customer*,brand-sales-exact,venezuela-unit-quantity,seller-cash-reconciliation,data-table-reload}.test.cjs tests/js/sab-pwa.test.mjs
```

El consolidador requiere la muestra HTTP completa. La opción `--write` regenera las tres matrices. Si se repite una ruta prevalece la última observación. El laboratorio usa PostgreSQL temporal, datos sintéticos, una red Docker interna y un origen HTTPS interceptado. Las peticiones externas están bloqueadas. Las 15 pruebas de JavaScript pasaron.

La suite de Hotel pasó con 2555 aserciones. En Hotel se creó, modificó y eliminó un registro de ensayo en cada formulario original de ubicaciones, categorías y tarifas en Chrome. Se comprobó por HTTP que un borrado rechazado por dependencias responde 409 y conserva la habitación vinculada. Así se evita que la vista retire una fila tras un falso éxito. En Caja se comprobó por HTTP la consulta de apertura, el rechazo de una caja ajena, la apertura de un turno propio, el rechazo del duplicado, la vista previa y el cierre. El ensayo en Chrome de Caja corresponde al listado. Configuración de cuenta recibió inicialmente 403 al consultar los planes. Tras autorizar la lectura con su permiso, Chrome verificó la respuesta 200. La creación de órdenes de cambio de plan queda fuera de esa autorización.

La ejecución se dividió en dos recorridos que comparten el inventario. Se usaron los primeros 158 resultados del primer recorrido y los 85 del segundo, sin solapamiento. Se interrumpió el primer proceso al iniciar la parte duplicada ya probada por el segundo. Se comprobó la secuencia completa contra el inventario y se repitió la consulta de planes. El barrido general usó el primer paquete compilado. La ampliación posterior de las rutas de escritura de Hotel se compiló en otro directorio temporal y se repitieron instalación, acceso, comparación con la web, exportación, Marcas, los tres formularios de Hotel, cierre y reapertura sin conexión. La tienda pública inicializa `products_cart` con un arreglo vacío. Se comprobó su conservación y la ausencia de otros valores en el almacenamiento de la ventana al desconectar.

Se compilaron 2550 módulos web y 9 de PWA en directorios temporales. Coincidieron las 946 huellas del manifiesto de fuentes. Hubo advertencias de Sass, fuentes, qz-tray y tamaño de paquetes. Los destinos públicos del proyecto quedaron intactos.

## Clientes y proveedores

En ambas vistas originales Chrome creó una persona sintética de tipo Venezolano, abrió su ficha desde el menú de la fila, cambió el nombre, comprobó el mismo identificador y esperó la recarga de la lista. El primer recorrido detectó un error de Vue al filtrar listas geográficas antiguas. Se corrigió el formulario compartido para usar el selector territorial existente. Se recompiló la web en un directorio temporal, se verificaron las 946 huellas y se repitieron los dos flujos en la PWA. La comprobación separada de la web abrió el diálogo de Clientes. El barrido de las demás rutas es anterior a esta corrección.

La suite de Clientes y proveedores pasó con 2754 aserciones, incluidas la lectura del perfil fiscal del cliente asignado sin permiso de edición y la denegación al cambiar de vendedor con el filtro activo. El guardado usa PersonRequest y PersonController del tenant. Se comprueban los permisos de cada tipo, los identificadores de dirección y el filtro por vendedor. El vendedor anidado se limita a nombre e identificador. Esta prueba cubre datos básicos. No se ha habilitado la gestión de credenciales de tienda ni la eliminación de direcciones existentes desde este formulario en la PWA.

## Informes y descargas

Con las vistas originales de Ventas, Compras, Compras de activos fijos, Cotizaciones y Notas de venta se abrieron los filtros, se repitió la búsqueda del mes de ensayo y se descargaron los formatos estándar PDF y Excel. Ventas incluyó también el PDF simple. Chrome comprobó once respuestas con adjunto y `no-store`. Se verificó la presencia de páginas con `pdfinfo` y la primera hoja de los XLSX con `unzip`. Esto comprueba los archivos y la interacción, sin conciliación contable de todas las celdas. La prueba eliminó las copias de ensayo. En uso normal, las descargas que guarda el usuario permanecen en su equipo al cerrar la sesión.

La suite de Laravel pasó con 3079 aserciones, incluidas las denegaciones por módulo, sucursal, vendedor e identificador de cola. El servidor exige el módulo de informes y la sucursal autenticada. Los identificadores de usuario de procesos en cola quedan excluidos. Las descargas conservan el permiso de la ventana y usan enlaces temporales revocados al terminar. La reapertura sin conexión se repitió en el perfil temporal con la versión que incluye Ventas. El correo y los formatos dinámicos en cola quedan fuera de estas pruebas. Los informes de gran tamaño se generan en memoria igual que en la web y no se probaron con volúmenes de producción.

## Regresión local tras incorporar Cotizaciones

Pasaron las 401 pruebas JavaScript de la selección anterior y la prueba HTTP integrada de Laravel con 3181 aserciones. Incluye denegaciones por sucursal incorrecta al guardar, edición por vendedor y consulta de compras del POS por vendedor. Falta contrastar historiales con movimientos de dos sucursales. Los 946 archivos del manifiesto de fuentes de Vite coincidieron con los de la carpeta de trabajo. La regresión en Chrome 159 repitió la comparación de Dashboard y Productos, la descarga de XLSX, el ciclo de Marcas y el retorno al acceso sin red. Las 243 rutas son evidencia acumulada de la fase. En la última compilación se repitieron rutas concretas, sin volver a recorrer todo el inventario.

## Cotizaciones sin cobros

En Chrome 159 se usó el formulario original para seleccionar un cliente y un producto sintéticos, generar la cotización y abrirla mediante su identificador. Tras editar la observación se volvió a consultar el documento. Conservó el mismo identificador, la observación nueva, una partida y el total de 100 VES. Se comprobó que no se solicitó asociar el documento a Caja. Se repitió el montaje de listado, alta y edición. La prueba de escritura usa la ruta de alta con identificador.

El mismo ensayo abrió después `/quotations/edit/{id}`, desplegó Información adicional, comprobó la primera observación y pulsó Guardar cambios con una segunda observación. La consulta posterior conservó el identificador, la nueva observación, una partida y 100 VES. La matriz asocia esta operación al patrón de edición y registra la ruta concreta de la empresa de ensayo. Para repetir el recorrido se usa `SAB_QUOTATIONS=1 bash tests/Browser/sab-modules.sh --pwa` con los compilados temporales.

La PWA limita las fichas a la sucursal y aplica el filtro de vendedor. Solo administración puede editar. Se excluyen los cobros, la conversión desde oportunidades y la edición de cotizaciones anuladas, de tienda o con documentos, notas de venta o pagos asociados. La búsqueda por nombre conserva los filtros de tipo y estado del cliente. El formulario Vue compartido omite la asociación a Caja cuando no hay cobros.

## POS interno y consultas auxiliares

Las cinco vistas del POS interno se contabilizan bajo Tenant. La vista de ejemplo de modules/Pos carece de ruta. Desde la ventana autenticada de POS rápido en Chrome se consultaron los historiales de ventas y compras, el catálogo de reportes de Caja y la tasa de cambio de ensayo almacenada en PostgreSQL. Las cuatro respuestas fueron privadas y sin almacenamiento. Se verificaron la estructura de las listas, la presencia de reportes y los importes positivos de compra y venta. No se hicieron cobros, consultas externas ni impresiones. Estas consultas directas no acreditan los diálogos de los historiales ni la generación de reportes de Caja.

Los historiales se filtran por establecimiento. Las ventas de usuarios sin administración se limitan al autor y las compras requieren administración y acceso a Compras. El catálogo conserva el control de acceso del módulo de Caja.

## Catálogos y trámites

Chrome 159 verificó alta, edición y eliminación en Vehículos, Conductores, Transportistas, Requisitos, Categorías, Bancos y Tipos de cliente. En Estados y Plataformas se verificaron alta y edición. Estas dos vistas no ofrecieron el botón de eliminación en el ensayo. Se probó además el listado de tipos de cliente sin indicar columna. Tras compilar en un directorio temporal se repitieron la instalación y reapertura sin conexión, la comparación de Dashboard y Productos, la exportación y el ciclo de Marcas. Pasaron 402 pruebas JavaScript.

El listado compartido espera la columna inicial antes de recargar tras un guardado rápido. Tipos de cliente y Categorías usan su única columna admitida. Vehículos, Conductores y Transportistas aceptan los campos publicados por cada listado y usan el primero cuando aún no se ha elegido uno. La prueba de DataTable reproduce un evento de recarga mientras sigue pendiente la consulta de columnas.

Los formularios de Trámites reciben el registro guardado y conservan los controles de sesión y permisos de los catálogos. La creación de un requisito sin selección explícita de archivo usa el valor falso del formulario original. Estados valida nombres en su propia tabla. La suite HTTP pasó con 3273 aserciones, incluidas edición, filtrado, nombres duplicados e identificadores incompatibles. En Categorías se conserva la imagen existente y se rechaza una ruta temporal enviada por el cliente. La carga de imágenes queda pendiente.

## Filtros, inventario y matrícula

Se probaron 59 filtros en Chrome desde los controles originales. La prueba introduce un valor de ensayo sin coincidencias, comprueba el campo y el valor transmitidos, exige una respuesta privada con HTTP 200 y verifica la tabla al limpiar el filtro. En 24 rutas se recuperaron las filas iniciales. Otras 35 empezaron vacías y siguen pendientes de una búsqueda positiva con registros. La matriz de rutas distingue ambas situaciones en la columna de acciones. Probar un filtro no acredita las demás operaciones de esa pantalla.

Se corrigió la presentación de matrículas sin hijo asociado y la búsqueda del nombre y descripción del plan a través de la relación correspondiente. La prueba ahora registra errores de JavaScript que Vue comunica por consola. Matrículas y Planes recuperaron un registro cada uno tras filtrar por nombre. En Grados y Secciones se completó el ciclo de alta, edición y eliminación con datos sintéticos.

En los nueve catálogos de datos adicionales de Inventario se creó un registro, se volvió a abrir y se editó sin cambiar su identificador. Se comprobó la recarga de la lista tras ambos guardados. El formulario compartido evita la superposición de los botones y conserva el diálogo cuando el guardado falla. La PWA comprueba el permiso del catálogo, la identidad del registro y los duplicados dentro de una transacción del tenant. La prueba HTTP integrada pasó con 3348 aserciones, incluidas denegación sin permiso, alta con respuesta 201, duplicado, edición con identificador distinto, registro inexistente y retirada de acceso.

## Límites de esta entrega

La sesión se vincula al usuario, establecimiento y tenant. Las rutas de lectura y acciones se autorizan individualmente. Los formularios originales pueden mostrar acciones que el servidor todavía rechaza. Quedan por validar de extremo a extremo la emisión fiscal, operaciones de POS, adjuntos, impresión desde las vistas originales, integraciones externas y guardados fuera de los casos acreditados. La prueba de papel anterior correspondía a otro recorrido. Sin despliegue ni cambios en el perfil personal del navegador.

## Consultas de Finanzas e Informes

En Ubuntu, Chrome ejecutó 6 consultas de Finanzas y 21 de Informes desde la PWA. Las 27 devolvieron HTTP 200 con protección de caché y el número de registros recibido coincidió con el de la tabla Vue. En 17 consultas hubo filas sintéticas y en 10 se verificó el resultado vacío. La matriz indica el resultado de cada ruta. Quedan por comprobar la exactitud de todos los importes y los demás controles de esas pantallas.

En Cuentas por cobrar se activó Estado desde Mostrar columnas y se eligió Vigente. En los informes por producto se buscó el producto de ensayo por nombre. Las primeras ejecuciones fallaron al buscar el estado oculto y al intentar seleccionar productos sin escribir. Se repitieron las cuatro rutas con los controles correctos. Se habilitaron la búsqueda remota de productos y las consultas de órdenes de entrega y productos con datos adicionales. Estas dos consultas exigen el permiso de la vista correspondiente y utilizan la sucursal autenticada.

Pasaron 20 pruebas JavaScript y la prueba HTTP integrada de Laravel con 3422 aserciones, incluidas denegaciones por sucursal ajena, falta de permiso e intento de imponer la identidad de sesión.

## Configuración, bandeja y existencias

Chrome verificó el cambio y la restauración de Venta interna (0101), Descuenta stock en Reparación (21) y la unidad KG. En cada caso se volvió a abrir la vista después de cada escritura y se leyó el estado guardado. El formulario compartido de tipos de operación usa POST. El GET antiguo sigue registrado en la web para los clientes anteriores y está bloqueado en la PWA. En la PWA los cambios de operación y descuento de stock requieren administrador y permiso de Configuración. No se modificaron los valores iniciales de los catálogos.

En Consistencia se comprobaron ocho series y la primera columna de la tabla. Descargas masivas mostró un documento sin iniciar la generación de PDF. La primera prueba de Bandeja se ejecutó sin filas por preparar los datos en el entorno HTTP equivocado. Tras añadir dos trabajos de usuarios distintos a la prueba de navegador, sólo apareció el del usuario conectado. Se comprobó el total tras recargar y que los botones de paginación estaban deshabilitados. No se descargaron archivos.

Inventario limitó la selección a la sucursal de la sesión. Se eligió un almacén, se verificó una fila con stock positivo y se recuperó la consulta inicial. En Kardex general se comprobó el aviso de producto obligatorio y se consultó un producto sintético. La PWA calcula los saldos con el método original, conserva en memoria la página solicitada y aplica los tipos de PostgreSQL sin vaciar la tabla compartida. Continúan pendientes las variantes por lotes y series, la exportación y la comprobación de saldos con historiales largos y concurrentes.

La compilación web temporal de Vite finalizó con avisos de Sass y tamaño de paquetes. Pasaron las 402 pruebas JavaScript seleccionadas y la última ejecución HTTP con 3641 aserciones. La prueba de Kardex verificó el identificador del movimiento, el formato del saldo, una página vacía, el rechazo de un almacén inexistente y la conservación de una fila de control en la tabla temporal. No se simuló una segunda sucursal con movimientos propios en esta prueba.

## Configuración y navegación desde los listados

En Chrome se probaron altas, ediciones y eliminaciones de motivos y tipos de comprobante para ingresos y gastos, medios de gasto y un método de cobro en efectivo de ensayo. Se verificaron ambos formularios de cada pantalla. La empresa de ensayo usa formato libre y el selector fiscal digital no aparece en esa modalidad. En Plataformas se probaron alta y edición. La prueba de Monedas compara el código, el símbolo, la descripción y el estado de VES tras editar y restaurar la descripción. La primera ejecución comparaba también el número de fila, que cambia al recargar.

En Cuentas bancarias se creó, editó y eliminó una cuenta ficticia sin saldo. En la PWA las escrituras requieren un administrador con Configuración. El servidor usa la configuración de sucursal del tenant y protege el saldo inicial y la moneda de una cuenta existente. Cuando no se exige sucursal se admiten cuentas compartidas sin establecimiento. Una prueba de eliminación detectó una discrepancia entre la columna de saldo y su copia exacta tras modificar sólo la columna en el laboratorio. La corrección comprueba ambos valores. Se repitió con un saldo de 0,000000000001 y con la copia exacta ausente. Queda pendiente probar concurrencia con movimientos bancarios.

En Atributos se comprobó el alta, la edición y la eliminación de un código de ensayo. La suite HTTP comprobó que un alta duplicada conserva el registro previo. En Afectaciones de IVA se intentó desactivar Gravado con productos asociados y se comprobó la negativa y el estado activo con una segunda consulta. El control compartido usa POST y revierte el interruptor si falla la petición. El GET anterior se conserva en la web y la PWA lo rechaza.

Se pulsó un enlace de Configuración hacia Cuentas bancarias y otro de Reportes hacia Consistencia de documentos. Se contrastaron los 34 y 29 destinos internos distintos de ambos listados con el registro HTTP. En Extras se compararon los textos y estados de diez tarjetas antes y después de recargar mediante la cabecera. No se abrieron wikis ni descargas externas. El indicador del generador de enlaces de pago en la plantilla original depende del módulo de Restaurante. La comparación de tarjetas sólo comprueba que el contenido se conserva.

El enlace a `/reports/purchases/general_items` comparte la vista Blade de `/reports/general-items`. Se incorporó como ruta adicional en la muestra y en el módulo Report. Chrome verificó el tipo `purchase` en la solicitud de la vista de compras. Las dos rutas usan el mismo componente original y la consulta se limita al establecimiento de la sesión. Por eso el número de rutas verificadas supera en una al de vistas con interacción.

En Ventas por producto, Chrome activó y desactivó «Ordenar por movimientos». Las tres consultas devolvieron HTTP 200. Se cotejaron descripción, movimientos y total con la respuesta y se recuperó la tabla inicial. La muestra tenía un producto, por lo que queda por comprobar el orden entre varios.

La última ejecución aislada de `bash tests/Browser/sab-modules.sh --pwa-http` pasó con 4005 aserciones, incluidas las comprobaciones de alcance del informe de compras. Las seis suites JavaScript seleccionadas pasaron 155 pruebas. Se usaron compilaciones temporales de Vite.

### Contabilidad · Resumen de ventas

La consulta y la descarga Excel de `/account/summary-report` exigen el permiso de resumen y toman la sucursal de la sesión. Las series y los documentos se consultan dentro de esa sucursal y del tipo 01. La relación original depende de campos de instancia que faltan durante la carga anticipada. La PWA agrupa las facturas por serie después de acotar la consulta. Se conservaron los cálculos del controlador.

Con `SAB_BROWSER_SUMMARY=1` el laboratorio marca la factura de ensayo como aceptada. En Chrome se consultó el año de la muestra y se comprobó una fila, el total de 232 Bs y la serie dentro del XLSX descargado. La primera prueba confundió el JSON con una página HTML y el selector por nombre exacto no encontró Buscar. Se corrigieron ambos en el verificador. La compilación temporal y las nueve pruebas de la PWA pasaron.

La repetición de `bash tests/Browser/sab-modules.sh --pwa-http` pasó con 4070 aserciones. Se comprobó por separado la factura aceptada y anulada, el rechazo de fechas invertidas, parámetros de sucursal y acceso sin el permiso correspondiente.

### Contabilidad · Exportaciones

En Chrome se eligieron las nueve opciones originales de `/account` y las tres de `/account/format`. Se verificaron el mes, el tipo enviado y la descarga de cada archivo. Se abrió el XML de las hojas de los once XLSX y se comprobó que SISCONT generara un TXT con contenido. En CONCAR y Venta se encontraron la serie FF01 y el importe de 232 Bs. No se comprobó la importación en software contable externo ni la configuración EJB. La prueba de Grifo comprueba la descarga y la estructura, sin certificar importes de combustible.

El primer intento de Compra devolvió 500 al formatear una fecha de vencimiento nula. Se corrigió el controlador compartido y se repitieron las tres descargas de formatos con éxito. Las consultas PWA usan la sucursal de la sesión y el permiso de cada pantalla. Se rechazan filtros de usuario y sucursal enviados por el navegador. Los archivos temporales SISCONT se eliminan después del envío.

El ensayo HTTP aislado pasó con 4172 aserciones, incluidas las descargas de CONCAR y Venta y las denegaciones por permiso, tipo, mes o parámetros de sucursal y usuario. Las seis suites JavaScript pasaron 155 pruebas. La regresión de Compra sin vencimiento se verificó en Chrome.

### Trámite documentario

Las pantallas originales de Acciones y Tipos de documento utilizan los permisos `documentary_actions` y `documentary_documents` respectivamente. La PWA valida el nombre único, el estado, la descripción y la correspondencia del identificador de edición. Se comprueban referencias en etapas de expedientes y expedientes antes de eliminar. Los dos controladores compartidos ahora ejecutan la consulta al limpiar el filtro de nombre.

Etapas y Tipos de trámite se verificaron con una búsqueda sin coincidencias, otra con una coincidencia y la recuperación del listado. Se recuperaron cuatro etapas y un trámite sintético. El primer ensayo de trámites tenía la lista vacía. Se agregó «Proceso QA» al laboratorio para poder contrastar el resultado. El ensayo de estas dos pantallas cubre búsqueda y limpieza. Quedan pendientes sus escrituras y relaciones.

Chrome verificó alta, búsqueda, limpieza, edición y eliminación de Acciones y Tipos de documento. El primer ensayo HTTP se detuvo por la reutilización de una variable de autorización en la propia prueba. Tras corregirla, la suite aislada pasó 4396 aserciones, incluidas denegaciones sin permiso, duplicados y discrepancias de identificador. Pasaron 155 pruebas JavaScript y la compilación temporal de la PWA. No se ensayó el borrado de un catálogo vinculado a un expediente.

### Expedientes y estadísticas

La muestra aislada contiene un expediente de la sucursal del usuario y otro con un identificador de sucursal diferente (999999). Se verificó en Chrome que las dos listas mostraran solo el local, devolvieran cero coincidencias al buscar el ajeno y recuperaran una fila al buscar el prefijo común y al limpiar el filtro. El alta simplificada se amplió en la siguiente prueba. Queda pendiente adjuntar archivos y derivar expedientes. Estadísticas mostró un trámite en proceso y devolvió los totales sin fichas individuales.

Se corrigieron la lectura de la respuesta paginada, la visualización sin etapa completada o remitente, la inicialización del periodo mensual y el tratamiento de la selección vacía de usuarios. La primera corrida detectó un error JavaScript al acceder a la fecha de una etapa inexistente y un 403 con la lista de usuarios vacía. Tras recompilar y repetir, las cuatro rutas pasaron. Las consultas PWA filtran por sucursal y los usuarios distintos del administrador requieren una etapa activa asignada. Queda pendiente el contraste funcional con un trabajador asignado e inactivo. Una guía sin persistir devuelve una lista vacía de adjuntos para evitar enlazar archivos sin guía.

La suite HTTP aislada completó 4465 aserciones y las seis suites JavaScript pasaron 155 pruebas. El compilado temporal de Vite terminó con advertencias de Sass, fuentes y tamaño. Las cuatro rutas se incluyen en los lotes de consulta reproducibles anteriores.

### Vista local interactiva en Ubuntu

Con las variables de compilación temporal y NODE_PATH del apartado de reproducción, desde Pro9 se puede abrir el laboratorio con `SAB_PWA_PREVIEW=1 bash tests/Browser/sab-modules.sh --pwa`. Chrome utiliza un perfil temporal, acceso automático de prueba y una red Docker interna. El origen de ensayo que muestra Chrome se intercepta dentro de esa ventana. No abrirlo en el navegador habitual ni usar credenciales o documentos reales. Cerrar la ventana termina la sesión. El modo de vista previa tiene un límite de 25 minutos. No equivale a instalar la aplicación en el perfil personal.

### Alta simplificada con una etapa

Chrome seleccionó el trámite, el cliente, la etapa, el estado y el responsable. Se guardó un código de ensayo y se comprobó que aparecía en la lista después de la navegación. El primer intento falló al pasar un objeto de remitente a la solicitud interna. Se corrigió la conversión a un arreglo y se repitió el recorrido. El guardado usa una transacción del tenant, toma el remitente del cliente y calcula el vencimiento en el servidor. Se rechazan identificadores de guías existentes y responsables ajenos a la sucursal. Los adjuntos y las derivaciones siguen pendientes.

La suite HTTP pasó 4518 aserciones. Se verificó la reversión del expediente y la primera guía ante un responsable inválido en la segunda etapa, la denegación sin permiso y la recuperación por número de seguimiento.

### Hoteles · Recepción y habitaciones

Chrome verificó los filtros de Recepción y Habitaciones con una búsqueda sin resultados, otra con una coincidencia y la recuperación de las dos habitaciones. La primera muestra solo contenía una habitación ocupada que impedía asignar huéspedes. Se añadió una disponible con tarifa de prueba. Desde la ocupada se volvió a Recepción, se abrió la disponible y se cotejó el cliente con la lista de huéspedes. En la salida se aplicó un recargo de 2,25 Bs y se comprobó que al quitarlo el total volviera a 232 Bs. En Productos se abrió y cerró el selector. Chrome confirmó el alquiler de la habitación 102 por 116 Bs con «Falta pagar». Recepción volvió a consultar las habitaciones y ya no mostró ninguna disponible. El primer intento detectó una clave duplicada en los datos de ensayo. Se corrigió la creación del alquiler inicial para usar el identificador generado por PostgreSQL y se repitió en una base nueva. Quedan pendientes registrar consumos, finalizar el cobro y emitir.

Se habilitó la búsqueda de Recepción con su permiso y se restringieron la sucursal de consulta de habitaciones y los datos de alquiler en la ventana PWA. La suite HTTP pasó 4570 aserciones, incluidos los rechazos de búsqueda sin permiso, sucursal explícita ajena y nombre inválido. El primer ensayo del selector de productos encontró botones ocultos de otros diálogos. Se corrigió el selector del verificador y se repitieron las cinco rutas con éxito.

### Comprobación local de Recepción y comprobantes

La repetición con `bash tests/Browser/sab-modules.sh --pwa-http` pasó una prueba con 4651 aserciones. Se usó un servicio de ensayo, un cliente de factura y la fecha de salida de Caracas. Se probó el rechazo sin permiso, con tarifa alterada, producto ajeno y nota vinculada. Reenviar la misma operación conservó una estancia y una línea de 116 Bs en VES sin nota. Otra operación sobre la misma habitación ocupada fue rechazada. El registro por la PWA solo admite deuda. Las 155 pruebas JavaScript de PWA y pagos pasaron.

En la vista previa se observaron respuestas 403 al abrir un comprobante, descargar el PDF, guardar un documento, consultar artículos de POS y buscar consignaciones por cliente. Se habilitó el detalle del comprobante con permiso de listado y filtros de sucursal, usuario y tipo documental. La suite HTTP verificó un documento autorizado y el rechazo de un identificador inexistente. La comprobación en Chrome se amplió en la siguiente ejecución. No se emitieron documentos reales.

### Catálogo POS, consignatarios y PDF de factura

Se repitieron cuatro rutas de POS con `SAB_QUERY_TEST=1`. En POS normal, rápido, garaje y pantalla completa se seleccionó Todos, se buscó un código inexistente y otro de ensayo, y se restauró el catálogo. En POS rápido, a 1440 × 960, la cabecera interceptó el clic central. El clic inferior funcionó sin forzar eventos. La repetición posterior al ajuste de la cabecera se detalla más abajo. Estas pruebas no procesaron ventas.

La ejecución de `bash tests/Browser/sab-modules.sh --pwa-http` pasó 4702 aserciones. Incluyó catálogo del almacén, rechazo de sucursal inyectada y filtro inválido, consulta de consignatarios para un cliente válido y rechazo de un identificador inexistente. En esta ejecución faltaba comprobar la selección en el formulario y la emisión.

Con `SAB_FILTERS=1` sobre /documents se filtró y recuperó la factura, se abrió el panel original y se verificó el producto. La primera respuesta PDF fue 200 pero la PWA no reconoció el adjunto. Se recompiló en un directorio temporal y Chrome descargó Factura.pdf. Se verificó con pdfinfo que contenía al menos una página y se cerró el panel. Las nueve pruebas de sab-pwa.test.mjs pasaron. El permiso se restringe a las facturas locales A4/A5 del usuario y sucursal, con generación en memoria. Solo se ensayó el formato predeterminado de la factura de forma libre. No se probaron archivos de HKA ni otros tipos de comprobante.

### Formularios de ventas y POS rápido

Se corrigió en el CSS compartido la superposición de la cabecera de POS rápido. En Chrome de escritorio a 1440 × 960 la cabecera terminaba a 168 px y Todos comenzaba a 132 px. Tras el cambio comienza a 190 px. El clic central abrió el buscador tanto en la web como en la PWA. Falta probar otros tamaños de ventana.

Al crear pedidos se reprodujo en la PWA una lectura de distrito antes de disponer de su descripción. Al editar se intentaba leer el símbolo de moneda antes de inicializar el producto, también en la web. Se ajustó la presentación de la ubicación y el estado inicial del editor. Se descartó un ensayo con el manifiesto anterior. El verificador ahora coteja el directorio de compilación de Chrome con el montado en Laravel. Con la nueva compilación temporal, la web y la PWA abrieron ambos formularios sin esos errores.

Con SAB_BROWSER_CONSIGNED=1 y SAB_QUERY_TEST=1 se buscaron clientes por nombre en los dos formularios de factura y en nota de venta. En factura estándar y nota de venta se seleccionaron el consignatario vinculado y su dirección. También se comprobó una búsqueda vacía de resultados y otra con una coincidencia en contratos, alta y edición de pedidos y edición de cotización. No se guardaron ventas. La suite HTTP completó 4752 aserciones, incluidas las consultas de dirección, el rechazo de una relación eliminada y la validación de parámetros. Los cuatro formularios de contratos, pedidos y cotización se verificaron en Chrome por separado.

### Panel clásico, compras, gastos y productos

La vista previa permitió reproducir seis respuestas 403 al alternar la versión del panel. En Chrome se abrió la vista clásica, se verificaron los datos generales, las ventas semanales, los balances, los deudores, los métodos de pago y el flujo de caja, y se volvió al panel de widgets. El resumen de la PWA usa los indicadores de la sucursal del usuario y excluye los contadores globales del tenant. La matriz conserva para el panel su clasificación de comparación entre web y PWA.

En Gastos y Compras de activos fijos el primer render consultaba listas antes de inicializarlas. Se inicializaron los arreglos y se compiló la web en un directorio temporal. La prueba de selección del proveedor cubrió búsquedas remotas en los formularios de gasto, compra, compra de activo fijo, orden y cotización de compra. En edición de compra, generación desde orden y liquidación se filtró la lista local. También se navegó desde Gastos hacia Nuevo. En los nueve recorridos se verificaron la búsqueda sin resultados y la selección por nombre. No se confirmó ninguna compra o gasto.

En la ficha del producto se visitaron Almacenes y Presentaciones, se volvió a General y se cotejó la descripción original. El editor de etiquetas recuperó la escala y el ancho iniciales tras acercar y alejar. No se guardaron cambios en el producto ni en el diseño. Pasaron 86 pruebas JavaScript de dashboard-kpi-exact, dashboard-originals, fixed-asset-purchase-exact, purchase-payment-validation, purchase-report-exact y sab-pwa.

La suite HTTP completó 4881 aserciones en PostgreSQL aislado. Se verificaron las seis consultas, la exclusión de totales globales, la denegación de otra sucursal y del perfil vendedor y el rechazo de un intervalo sin fechas.

## Facturación de contado desde las vistas originales

En Chrome local, POS Garage y Facturación generaron facturas de 100 Bs con datos sintéticos en forma libre. Se verificaron el número mostrado, la lectura del registro y la confirmación de caja. Cada flujo rechazó cambios de sucursal, número manual, cliente inexistente, serie inexistente, almacén ajeno y tipo de comprobante con HTTP 403. El reenvío de cada solicitud ya procesada devolvió 409. Son pruebas secuenciales y no cubren concurrencia.

El primer intento del formulario guardó FF01-00000104 pero el 403 posterior dejó el pago sin vínculo en cash_document_payments. Se exigió la confirmación de un vínculo de caja preexistente también cuando el formulario omite el indicador del POS. La repetición FF01-00000105 y la venta del POS FF01-00000103 tuvieron un pago, un registro de caja y un vínculo de pago cada una en PostgreSQL. Se corrigieron además las consultas de artículos y bloqueo de emisión. Una interrupción entre guardar y confirmar sigue siendo un riesgo del flujo en dos solicitudes. Verificar el comprobante antes de repetir una venta.

Se acotó la prueba a caja abierta, vendedor propio en el formulario, numeración automática y operación nacional. Quedan fuera crédito, anticipos, consignados, emisión externa e impresión automática. Pasaron 155 pruebas JavaScript de pagos y PWA. Para repetir en el laboratorio aislado después de preparar las variables y el inventario de esta guía, ejecutar los dos casos por separado e incluir ambos registros en la cobertura de Chrome.

```bash
grep -F '["/pos/garage",' "$tools/pages.jsonl" > "$tools/pos-venta.jsonl"
grep -F '["/documents/create",' "$tools/pages.jsonl" > "$tools/form-venta.jsonl"
SAB_POS_INVOICE=1 SAB_QUERY_TEST=1 SAB_SWEEP="$tools/pos-venta.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/pos-venta.log" 2>&1
SAB_FORM_INVOICE=1 SAB_QUERY_TEST=1 SAB_SWEEP="$tools/form-venta.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/form-venta.log" 2>&1
```

La regresión HTTP de este lote pasó con 4906 aserciones en PostgreSQL aislado.

## Preferencias visuales y consulta de comprobantes

El panel original Estilos y temas usa el permiso de configuración visual. En la PWA cambiar el modo claro u oscuro, la distribución del POS, el menú compacto o el tema instalado envía una preferencia a la vez. La escritura general de configuraciones sigue restringida. En Chrome se probó la selección del tema Marino y el cambio del menú compacto, con lectura de ambos valores tras la recarga. Quedan por probar las otras opciones del panel y la carga de archivos.

La búsqueda PWA por serie respeta la sucursal y el alcance del usuario. El ensayo usa la factura sintética FF01-100 del día. La consulta de 231 Bs debe fallar y la de 232 Bs debe mostrar el número correcto. Para incorporar las dos pruebas junto a las anteriores, añadir el registro resultante a los argumentos de --chrome.

```bash
grep -E '^\["/(list-settings|search)",' "$tools/pages.jsonl" > "$tools/visual.jsonl"
SAB_VISUAL_TEST=1 SAB_QUERY_TEST=1 SAB_SWEEP="$tools/visual.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/visual.log" 2>&1
```

La regresión HTTP completó 4975 aserciones con el permiso visual asignado para la prueba positiva y retirado para la negativa.

## Producción, molienda, embalaje y restaurante

La prueba de máquinas depende de que el tipo se cree primero. Se usa un nombre único y se comprueba la respuesta de guardado y el registro visible en el listado original. Las altas aceptan únicamente campos del formulario de creación. Se verifica el tipo activo en el tenant. El filtro de productos terminados agrupa la descripción, el código de barras y el código interno para evitar que una coincidencia omita los filtros de producto. La búsqueda PWA limita además el almacén y el estado del artículo. El indicador de ensayo prepara un producto terminado exclusivamente en la base desechable.

Estos lotes se reproducen tras compilar en el directorio temporal de la guía. Se añaden ambos registros a la opción --chrome de la matriz.

```bash
printf '["/%s",200,true,true,true]\n' machine-type-production/create machine-production/create production mill-production packaging production/create packaging/create mill-production/create > "$tools/produccion.jsonl"
printf '["/restaurant/%s",200,true,true,true]\n' supplies modifier-groups promotions configuration > "$tools/restaurante.jsonl"
SAB_MACHINE_TEST=1 SAB_QUERY_TEST=1 SAB_SWEEP="$tools/produccion.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/produccion.log" 2>&1
SAB_RESTAURANT_TEST=1 SAB_QUERY_TEST=1 SAB_SWEEP="$tools/restaurante.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/restaurante.log" 2>&1
```

Se confirmaron ocho rutas de Producción y cuatro de Restaurante con Chrome. Los filtros de fecha devolvieron colecciones y ambas búsquedas de artículos pasaron de cero a una coincidencia. El diálogo de molienda aceptó 12 de entrada y 10 de salida. La primera ejecución cerró sesión con una consulta auxiliar en vuelo que recibió 401. Al esperar la carga completa se verificaron áreas de preparación y tablas de artículos con 200 antes del cierre 204.

En Restaurante se verificaron la creación de un insumo con unidad activa y costo 12 y la de un modificador con opción manual, ambas con usuario administrador y confirmación en el listado. También se navegó por tres pestañas y se canceló un banner tras editar el nombre. No se ensayaron edición ni baja de las altas, modificadores vinculados a productos, publicación de promociones, movimientos de existencias ni confirmación de procesos de fabricación, molienda o embalaje.

La regresión HTTP completó 5056 aserciones. Incluye el rechazo de identificadores de edición, tipo de máquina inexistente, campos ajenos, filtros mal formados y operaciones sin el módulo de Producción.

## Suscripciones

Chrome completó ocho rutas. Se guardaron tres días de anticipación para generar la orden y se comprobó el valor después de recargar. La ruta exige el permiso original de recordatorios y admite únicamente el campo de anticipación. La validación limita el entero al rango de PostgreSQL. Esta prueba no envía recordatorios, no crea órdenes y no llama a pasarelas de cobro.

Se probaron filtros remotos en planes y pagos, limpieza de filtros locales en pendientes y cambio reversible de visibilidad en recibos. En los dos listados de clientes se abrió el alta, se introdujo un nombre y se canceló. En la ficha del plan se rellenaron los datos y se seleccionó RIF sin enviar la suscripción. El ensayo no cubre altas de clientes de suscripción, modificación de planes o conciliaciones.

```bash
grep -E '^\["/(full-suscription/(payment-reminders|pending-payments|receipts)|full_suscription/(client|client/childrens|payments|plans|plans/1))",' "$tools/pages.jsonl" > "$tools/suscripciones.jsonl"
SAB_REMINDER_TEST=1 SAB_QUERY_TEST=1 SAB_SWEEP="$tools/suscripciones.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/suscripciones.log" 2>&1
```

La suite HTTP pasó con 5108 aserciones. Se comprobaron el permiso, los valores fuera de rango, el rechazo de campos adicionales y la restauración de los días de anticipación en una base aislada.

## Inventario y Libro Mayor

El filtro por variantes podía dejar el resultado vacío y ocultar el campo de código de barras. La vista Vue original ahora espera el siguiente renderizado y solo enfoca el campo cuando existe. Se limita la selección PWA de almacenes y la consulta de lotes a la sucursal del usuario. El filtro de lotes admite las columnas declaradas por el controlador. Para reproducir el ensayo con el compilado actualizado y añadir su registro a la matriz, ejecutar lo siguiente.

```bash
grep -E '^\["/(inventory-review|item-lots|accounting_ledger)",' "$tools/pages.jsonl" > "$tools/inventario-libro.jsonl"
SAB_QUERY_TEST=1 SAB_SWEEP="$tools/inventario-libro.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/inventario-libro.log" 2>&1
```

El recorrido en Chrome devolvió una fila, cero y una al activar y desactivar variantes. Las seis consultas con sucursal o almacén inexistentes devolvieron 403 y no-store. Se buscó una serie de lote y se limpió el filtro. En Libro Mayor se cotejó el selector con los meses devueltos por el servidor y se seleccionó el único mes del ensayo. No se alteró stock ni se exportó el libro.

## Administración, configuración y plantillas

El listado de usuarios de la PWA omite api_token. La vista original oculta las acciones de mostrar y copiar cuando falta el valor. El ensayo de Chrome comprueba la respuesta y los botones. En Usuarios y Sucursales se editaron campos de altas temporales y se cancelaron tras abrir Permisos y Dirección secundaria. En Empresa se restauró el nombre comercial. En Webhooks se canceló la edición sin enviar solicitudes al destino. La PWA permite crear campos personalizados y variables a administradores con acceso de configuración. Se ensayó un campo de texto y una variable con dos valores. Se rechazaron referencias a registros existentes para impedir ediciones a través del alta.

El laboratorio tenía entradas antiguas sin metadatos de imagen y sin tickets habilitados. Las consultas de plantillas de la PWA enumeran los directorios instalados con imagen, sin reconstruir tablas al abrir la pantalla. Los identificadores de vista previa se usan solo en el catálogo visual. La plantilla de órdenes de entrega consumía la respuesta como arreglo y efectuaba peticiones HEAD síncronas. Ahora usa el atributo formats y comprueba la información de guía devuelta por el servidor. Chrome decodificó las imágenes originales de factura, ticket y preimpreso. La instalación carece de image_guide.png. Se verificó la actualización y el aviso de ausencia. No se activaron formatos ni se generaron impresiones.

Se verificaron las pestañas de Avanzado y WhatsApp, los selectores de color móvil, tareas y series y el cambio reversible de modo cliente. No se programaron tareas ni se enviaron mensajes. Para repetir en el laboratorio con los compilados temporales actualizados, añadir los registros siguientes a --chrome.

```bash
printf '["/%s",200,true,true,true]\n' configurations/{pdf_templates,pdf_templates/ticket,pdf_guide_templates,pdf_preprinted_templates} users establishments companies/create configurations/{webhooks,custom-fields,product-variables} > "$tools/admin.jsonl"
printf '["/%s",200,true,true,true]\n' advanced whatsapp-bot/configuration app/configuration tasks series-configurations offline-configurations > "$tools/ajustes.jsonl"
printf '["/%s",200,true,true,true]\n' charge_discounts bussiness_turns mi_tienda_pe > "$tools/tienda.jsonl"
SAB_ADMIN_TEST=1 SAB_QUERY_TEST=1 SAB_SWEEP="$tools/admin.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/admin.log" 2>&1
for lote in ajustes tienda; do
  SAB_QUERY_TEST=1 SAB_SWEEP="$tools/$lote.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/$lote.log" 2>&1
done
```

Se cotejaron las cinco columnas y las cuatro filas del catálogo de cargos y descuentos con una sesión web separada. Se cambiaron las pestañas de Giros de negocio sin modificar su activación. La integración MiTienda enviaba una lista vacía cuando todavía no existía configuración, por lo que la sucursal seleccionada no llegaba al servidor. El formulario ahora recibe un objeto con establishment_id y la consulta PWA verifica la sucursal del usuario. El ensayo comprobó las series devueltas y no guardó la integración.

La regresión HTTP pasó con 5191 aserciones, incluidas consultas de plantillas sin cambios en la tabla de formatos y rechazos por permisos e identificadores de edición.

## Formularios y comparación de las 23 rutas que solo tenían prueba de carga

En Ubuntu y Chrome, con el tenant sintético, se comprobaron 16 interacciones adicionales y siete comparaciones con la web. La matriz identifica la acción exacta por ruta. Las comparaciones usan una sesión web separada y cotejan textos, enlaces, estados y estilos de los controles seleccionados. No constituyen una comparación píxel por píxel. El pago de POS se comparó sin cobrar.

En Traslados se eligió el almacén, se buscó un producto sin índice de texto y se consultó su existencia. Se mantiene el filtro de almacén al buscar por descripción, código o código de barras. En Devoluciones se seleccionó el producto y se cerró el diálogo. En Oportunidades de venta y órdenes de entrega se verificaron búsquedas sin resultados y con cliente seleccionado. La orden derivada de cotización también comprobó el cliente inicial y la consulta de su dirección. En notas se agregó y quitó una partida sin emitir. En Comercio electrónico se recorrieron nueve pestañas.

Las pruebas no acreditan todas las escrituras, las combinaciones de permisos ni las integraciones externas. La regresión HTTP ampliada pasó con 5381 aserciones. Con acceso exclusivo a Contingencias se comprobó la apertura del formulario, catálogos, búsqueda de clientes y consulta de consignados. El alta ordinaria de facturas por GET y POST devolvió 403. La interacción de Chrome usó el perfil de ensayo con permisos amplios. Se mantienen separadas las PWA preexistentes.

Para repetir las pruebas con los compilados temporales y las variables de entorno indicadas arriba se pueden usar estos lotes.

```bash
printf '["/%s",200,true,true,true]\n' devolutions/create sale-opportunities/create transfers/create > "$tools/batch37.jsonl"
printf '["/%s",200,true,true,true]\n' cuenta/configuration cuenta/payment_index extra_info_items guest-register/pending-payment inventories/configuration lista live-app pos/payment > "$tools/compare37.jsonl"
printf '["/%s",200,true,true,true]\n' bank_loan/create company_accounts/create contingencies/create dispatches/create dispatches/create_new/quotation/1 documents/note/1 ecommerce/configuration login-page order-forms/dispatch-create/1 > "$tools/forms37.jsonl"
printf '["/%s",200,true,true,true]\n' claims finances/income/create order-forms/create > "$tools/last37.jsonl"
for lote in batch37 compare37 forms37 last37; do
  SAB_QUERY_TEST=1 SAB_SWEEP="$tools/$lote.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/$lote.log" 2>&1
done
bash tests/Browser/sab-modules.sh --pwa-http
```

## Guardado de Cuentas contables y configuración de inventario

Desde los formularios originales de la web se guardó y restauró cada cambio en bases PostgreSQL temporales independientes. En Cuentas contables se mantuvieron los ceros iniciales de `008765` y se cotejaron los ocho campos después de cada recarga. En Inventario se cambió Revisión de inventario, se leyó de nuevo el registro y se restauró su estado inicial. También se comparó con la sesión web antes y después. Esta ruta pasó de comparación a interacción en la matriz.

Ambos guardados requieren configuración avanzada y el identificador del registro vigente de la empresa. Inventario mantiene además el requisito de administrador de la PWA. Solo se admiten las claves de cada formulario. Estos ensayos no generaron asientos contables ni movimientos de existencias.

```bash
for ruta in company_accounts/create inventories/configuration; do
  lote="${ruta%%/*}"
  printf '["/%s",200,true,true,true]\n' "$ruta" > "$tools/$lote.jsonl"
  SAB_QUERY_TEST=1 SAB_SWEEP="$tools/$lote.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/$lote.log" 2>&1
done
```

La regresión HTTP conjunta pasó con 5576 aserciones. Verificó la denegación sin el nivel avanzado, identificadores ajenos al registro activo, campos adicionales y valores inválidos. Se confirmó que los rechazos dejaron ambos registros intactos y que se recuperaron los valores iniciales tras las escrituras.

## Diseño del acceso del tenant

La ruta `/login-page` usa el formulario de SAB. Para editarlo en la PWA se exige administrador y el permiso de configuración visual. La vista recibe el tipo de usuario y los ajustes de acceso. Al guardar preferencias se rechazan campos ajenos al formulario y los enlaces deben usar HTTP o HTTPS. La imagen se guarda por su propia ruta con nombre generado en el servidor. Se reutilizan el saneamiento de SVG y el procesamiento de WebP de SAB.

En Chrome se cambió un enlace a `https://example.test/qa` sin visitar el destino y se restauró su valor visible. Se comprobó el resultado tras ambas recargas. El formulario subió sucesivamente PNG, SVG y WebP de 4 × 4 píxeles. En cada caso se recargó la vista, se verificó el origen del recurso y se decodificó la imagen. El servidor del laboratorio solo expone los fondos de prueba desde su almacenamiento temporal, que se elimina al salir. Este ensayo no acredita la persistencia de imágenes en otra instalación ni modifica el acceso sin conexión.

```bash
printf '["/login-page",200,true,true,true]\n' > "$tools/login39.jsonl"
SAB_QUERY_TEST=1 SAB_SWEEP="$tools/login39.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/login39.log" 2>&1
bash tests/Browser/sab-modules.sh --pwa-http
```

La regresión HTTP pasó con 5635 aserciones. Se comprobaron permisos de administrador, rechazo de enlaces con protocolo no permitido, identificadores de imagen enviados como preferencias, posiciones inválidas y cargas sin archivo.

## Libro de Reclamaciones

Chrome verificó filtro por código y limpieza, alta y baja de un canal temporal, creación, edición y eliminación de un estado. También abrió tres veces la configuración del widget, cambió la visibilidad de la empresa y restauró el valor original. Se usó el perfil administrador con el módulo habilitado. Las solicitudes externas quedan bloqueadas en el laboratorio. No se probó el envío de correo, la publicación de un widget ni el acceso externo al QR.

```bash
printf '["/claims",200,true,true,true]\n' > "$tools/claims40.jsonl"
SAB_QUERY_TEST=1 SAB_SWEEP="$tools/claims40.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/claims40.log" 2>&1
```

## Continuidad de la fase 4

El trabajo continúa en la carpeta principal Pro9 de la rama `develop`. La cobertura de las 244 rutas admitidas acredita acciones concretas de la matriz. No acredita todos los permisos ni todas las operaciones de cada módulo. En este corte, 26 filas mencionan alguna acción sin guardar, emitir, confirmar, enviar o cobrar. Hay que cruzarlas con los ensayos específicos de cada flujo antes de contar lo pendiente. La factura estándar tiene un ensayo adicional de emisión por 100 Bs. En cotizaciones se probó la búsqueda de cliente en `/quotations/edit/1` y se guardó desde ambas rutas con un registro creado en el mismo ensayo.

- La regresión HTTP de Reclamos pasó con 5876 aserciones, incluidas asignación, actualización, catálogos y permisos. Para repetirla se usa `bash tests/Browser/sab-modules.sh --pwa-http` con los compilados de prueba.
- Revisar en particular los guardados de compras, gastos, pedidos y entregas y las operaciones con efecto fiscal o de inventario. Conservar las interfaces web y excluir las PWA preexistentes. Probar solo con empresas sintéticas y sin envíos externos.

## Oportunidades de venta

Chrome en Ubuntu abrió el formulario original, buscó cliente y artículo y guardó una oportunidad por 116,00. El ensayo comprobó la presencia del producto en el PDF A4 descargado. Desde el listado abrió Editar, modificó la observación y verificó el mismo ID, UUID, número, una partida y el total. Se corrigió la lectura de la descripción del impuesto y el formato de las listas de descuentos, cargos y atributos que utiliza Vue para recalcular.

El servidor rechazó siete solicitudes con ID sin UUID, UUID distinto, adjuntos, sucursal ajena, cliente inexistente, almacén ajeno y etiquetas HTML en la descripción. Se comprobó `no-store` en esos rechazos. Los identificadores ajenos se simularon con valores inexistentes. No se ensayaron la conversión, el envío de correo ni la impresión física de este PDF. La edición se limita a oportunidades visibles en la sucursal, abiertas, sin adjuntos ni documentos vinculados según el filtro del servidor.

Con los compilados temporales y las variables del laboratorio configurados, ejecutar desde Pro9 en una base de ensayo nueva.

```bash
printf '%s\n' '["/sale-opportunities/create",200,true,true,true]' > "$tools/sale41.jsonl"
SAB_QUERY_TEST=1 SAB_SWEEP="$tools/sale41.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/sale41.log" 2>&1
```

Tras el cambio pasaron la regresión HTTP general (una prueba con 5876 aserciones), las nueve pruebas JavaScript de la PWA y el recorrido específico de Chrome. La matriz combina registros de varios ensayos locales.

## Búsqueda de artículos en Pedidos

En `/order-notes/create` Chrome seleccionó un cliente, buscó el código interno `MOCK-ITEM-VES-001` y añadió una partida al formulario original. Se verificó la fila por 116 Bs y el cierre de sesión. Se comprobó que el código interno usado como código de barras devolviera una lista vacía. La búsqueda de dos caracteres recibió HTTP 422 y el filtro adicional por identificadores recibió HTTP 403. Las tres respuestas de control incluyeron `no-store`.

La PWA usa el primer almacén del establecimiento activo para los artículos y admite servicios. Se filtran los clientes habilitados según el vendedor, se omite el precio de compra y se admite la búsqueda por código de barras, código interno, descripción o texto de filtro. El ensayo utilizó un almacén con existencias. Quedan por comprobar una segunda sucursal, la búsqueda por serie y la edición de partidas guardadas.

```bash
printf '%s\n' '["/order-notes/create",200,true,true,true]' > "$tools/order43.jsonl"
SAB_QUERY_TEST=1 SAB_SWEEP="$tools/order43.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/order43.log" 2>&1
```

## Guardado de Pedidos y anticipos

En una misma empresa de prueba se crearon dos pedidos distintos desde el formulario original. Chrome comprobó el mensaje de registro, el identificador, la única partida, su código de producto y el importe de 116 Bs en la segunda consulta de cada pedido. En el primer recorrido se conservó el anticipo por defecto. El servidor aplicó el medio de pago configurado y la ficha mostró 116 Bs en efectivo con destino a caja. En el segundo se eliminó la fila de anticipo antes de generar el pedido y se comprobó la lista vacía después de guardarlo.

Los anticipos referenciales del alta usan la misma validación del servidor que los añadidos durante la edición, dentro de la transacción del pedido. Se verificaron seis rechazos en ambos recorridos por identificador previo, sucursal, cliente, anticipo incompleto, almacén o artículo inválidos. El recorrido con anticipo también rechazó un destino incompatible y un importe de 117 Bs que superaba el total. La confirmación carga una ficha limitada a la sucursal con el filtro del vendedor. No se probó el cobro de una factura derivada del pedido.

Repetir ambos recorridos en la misma base de ensayo y usar los dos registros al regenerar la matriz. Con el contenedor de ensayo activo y las variables del navegador del laboratorio se puede ejecutar lo siguiente.

```bash
SAB_QUERY_TEST=1 SAB_ORDER_ADVANCE=1 SAB_SWEEP="$tools/order43.jsonl" node tests/Browser/sab-pwa.cjs > "$tools/order48c.log" 2>&1
SAB_QUERY_TEST=1 SAB_SWEEP="$tools/order43.jsonl" node tests/Browser/sab-pwa.cjs > "$tools/order48d.log" 2>&1
```

## Edición de pedidos en el formulario original

En Chrome se abrió la edición directa de dos pedidos guardados con una partida de 1,16 unidades a 100 Bs y total de 116 Bs. Los dos formularios guardaron una observación y mostraron la confirmación. En el pedido sin anticipo se abrió la ventana de edición de la partida, se cambió la cantidad a 2 y se cotejó la fila por 200 Bs. El pedido con anticipo mantuvo 116 Bs. Una consulta posterior comprobó la observación, la misma partida con su identificador original, la cantidad, el importe y la conservación de los anticipos. La ruta fija `/order-notes/edit/1` cubre la búsqueda de cliente. La matriz incorpora las rutas de los registros creados al probar el guardado.

En cada edición se rechazaron cuatro solicitudes adicionales. Se alteraron el número anterior de anticipos, el identificador de partida, el establecimiento y el identificador de pedido. La consulta final confirmó que se conservaba la observación válida. Se corrigió el filtro para pedidos directos cuyo vínculo de cotización vale cero y se pasó la configuración del formulario al diálogo original. Se utilizó Vite con salida temporal para probar el cambio en Chrome. Las pruebas cubrieron el perfil administrador de la empresa sintética y una sola partida por pedido. Queda pendiente contrastar el movimiento de inventario entre dos almacenes.

La vista de edición consultaba el catálogo del modal y recibía 403. Se habilitó la consulta de artículos para administración con permiso de Pedidos, con los filtros de almacén del establecimiento actual. Se corrigieron la espera del catálogo, la validación del importe que impedía actualizar una cantidad, el recálculo de totales y el intento de enfocar un campo ausente al cerrar el diálogo. La compilación de verificación se hizo en un directorio temporal. La regresión HTTP general pasó con 5876 aserciones y las nueve pruebas JavaScript de la PWA pasaron.

Se consultaron las existencias del artículo 2 en la base PostgreSQL desechable. El almacén 1 partió de 8 unidades y después de crear y editar el pedido 2 tenía 6. La partida 2 guardada en ese pedido marcó 2 unidades por 200 Bs. En la edición del pedido 3 se corrigió una expectativa del ensayo que confundía la cantidad de partidas con la cantidad de unidades. El pedido 6 confirmó la cantidad inicial de 1,16 y el anticipo de 116 Bs durante la edición de la observación. La cifra de existencias incluye solo datos de ensayo.

La ejecución final sin anticipo usó el pedido 9 y dejó 1,68 unidades en el almacén 1 frente a las 3,68 anteriores a su alta. La partida 9 registró 2 unidades por 200 Bs. La regla de cobertura exige las dos consultas de edición, la actualización y el catálogo empleado en el cambio de cantidad.

## Contratos

Chrome dio de alta un contrato directo por 116 Bs en la empresa sintética. Se seleccionaron cliente y artículo desde búsquedas remotas del formulario original. La relectura confirmó el identificador y el total. Se pulsaron Imprimir A4 y Descargar A4 con el navegador de prueba. Las dos descargas de `Contrato.pdf` incluyeron al menos una página y la descripción de la partida. Se verificó el contenido con `pdfinfo` y `pdftotext`.

Se comprobaron siete rechazos al intentar modificar un contrato existente, asociar una cotización, usar otra sucursal, seleccionar un cliente inexistente, agregar un pago, forzar otro almacén e insertar etiquetas en la descripción. La ficha y el PDF aplican el filtro de vendedor, cliente visible y establecimiento. Las opciones de correo y el cobro de Contratos quedan pendientes. El recorrido A4 descargó archivos locales.

```bash
printf '%s\n' '["/contracts/create",200,true,true,true]' > "$tools/contract49.jsonl"
SAB_QUERY_TEST=1 SAB_SWEEP="$tools/contract49.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/contract49d.log" 2>&1
```

## Crédito bancario

Con una cuenta de ensayo en VES creada exclusivamente por la variable `SAB_BROWSER_LOAN=1`, Chrome seleccionó la cuenta, escribió un número de préstamo y agregó una partida por 100 Bs de capital y 0,01 Bs de interés. Se verificaron los importes en los tres campos antes del alta y al recuperar la ficha. Las cuotas de 33,34, 33,34 y 33,33 Bs sumaron exactamente 100,01 Bs. El diálogo de confirmación mostró el número de ensayo. La PWA permite registrar el crédito en el establecimiento de la sesión y consultar la ficha con su desglose.

El formulario usaba sumas binarias y redondeaba cada cuota por separado. Para este importe tres cuotas de 33,34 habrían sumado 100,02 Bs. La interfaz ahora usa los métodos decimales del proyecto y distribuye el residuo por orden de cuota. La API vuelve a sumar el capital, los intereses y el calendario con aritmética exacta. Rechazó siete solicitudes con identificador previo, sucursal ajena, cuenta inexistente, pago asociado, total alterado, primera cuota modificada e interés de tres decimales. Se efectuaron altas de ensayo en PostgreSQL local. Quedan por verificar el préstamo en moneda extranjera, la anulación y el registro de pagos posteriores.

```bash
printf '%s\n' '["/bank_loan/create",200,true,true,true]' > "$tools/loan50.jsonl"
SAB_BROWSER_LOAN=1 SAB_LOAN_TEST=1 SAB_QUERY_TEST=1 SAB_SWEEP="$tools/loan50.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/loan52a.log" 2>&1
```

El entorno usó salidas temporales de Vite para la web y para la PWA. Los archivos del producto listos para publicación se conservan en su estado previo. Las 26 filas de la matriz que aún mencionan alguna acción pendiente se cuentan por ruta.

## Alta de Gastos con proveedor

En la base temporal Chrome buscó primero un nombre inexistente y luego seleccionó el proveedor de ensayo por nombre. Desde el formulario original se añadió una partida por 17,25 Bs y se eliminó la fila automática de pago antes de generar el gasto. Se confirmó el número visible en el diálogo y se contrastaron la descripción, el monto y el identificador al recuperar la ficha. La prueba pulsó Imprimir A4 y leyó la descripción directamente del archivo `Gasto.pdf` con `pdftotext`.

La primera ejecución produjo el PDF con disposición en línea. Se adaptó la respuesta de esta ruta para la descarga privada con el nombre que espera la PWA. Se comprobaron siete rechazos por ID previo, establecimiento ajeno, proveedor inexistente, pago adjunto, total alterado, monto con tres decimales y etiquetas en la descripción. El alta no registró ningún pago en la caja de ensayo.

```bash
printf '%s\n' '["/expenses/create",200,true,true,true]' > "$tools/expense53.jsonl"
SAB_QUERY_TEST=1 SAB_EXPENSE_TEST=1 SAB_SWEEP="$tools/expense53.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/expense53c.log" 2>&1
```

La matriz repite las evidencias anteriores y sustituye las acciones de los formularios ampliados en este corte. La prueba de regresión de Laravel pasó con 5876 aserciones antes del cambio de Gastos. Las nueve pruebas JavaScript del piloto pasaron después de agregar la ruta de descarga de Gastos. El contador de filas con alguna operación mencionada como pendiente sigue siendo una ayuda para revisar la matriz. Las operaciones de escritura de las pantallas de ajustes, compras y documentos requieren pruebas específicas.

## Ingresos en caja

La sesión Chrome de administración registró un ingreso de ensayo en `/finances/income/create`. La ficha de confirmación y una segunda lectura comprobaron el mismo registro. El documento mostró una partida de 23,15 Bs y un pago en efectivo por 23,15 Bs. El servidor comprobó en la relación de pagos globales la asociación a una caja del usuario. La prueba verificó la descripción al extraer el texto del PDF A4 descargado. Se usó el destino de caja del laboratorio.

En la PWA se comprueba el establecimiento activo y se valida la igualdad exacta entre detalle, total, importe original y aplicación. Se utilizan el servicio de importes de SAB y su transacción en PostgreSQL. Se rechazaron ocho variantes con identificador previo, establecimiento incorrecto, total distinto, ausencia de cobros, destino ajeno, medio inexistente, monto de origen incompatible o importe con más de dos decimales. Quedan para ensayos específicos los cobros con cuentas bancarias, los cobros en otra moneda, la anulación y la conciliación al cierre de caja.

```bash
printf '%s\n' '["/finances/income/create",200,true,true,true]' > "$tools/income54.jsonl"
SAB_QUERY_TEST=1 SAB_INCOME_TEST=1 SAB_SWEEP="$tools/income54.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/income54b.log" 2>&1
```

La regresión HTTP posterior al guardado de Gastos pasó con 5876 aserciones. Las filas de Gastos, Contratos e Ingresos ocultan el UUID de sus documentos en la matriz. Los comandos de reproducción de cada apartado parten de la raíz de SAB y requieren las variables del laboratorio de pruebas descritas al principio del informe.

## Cotización y orden de compra

En Chrome se guardó una solicitud con un proveedor y tres unidades sin precio. Se comprobó la partida por relectura y en PDF A4. El guardado fallaba porque el cálculo exigía un total a una línea que solo lleva cantidades. El ensayo de regresión cubre este caso.

Al generar la orden, el primer intento conservó los 50 Bs del catálogo después de escribir 40 Bs. Se corrigió la entrada del cálculo en el componente Vue original. Tras recompilar en un directorio temporal, la pantalla y la orden releída mostraron tres unidades por 120 Bs a 40 Bs por unidad. La orden conservó el vínculo con la cotización. También se guardó una orden directa por 55,25 Bs y se verificaron el producto y su PDF A4.

El servidor comprueba establecimiento, permiso, proveedor habilitado y almacén. Coteja las cantidades agrupadas por artículo con la solicitud inicial. Se ensayaron nueve rechazos en la cotización y nueve en la orden directa. En la conversión se probaron además solicitudes con otra cantidad, un proveedor inexistente y un almacén incorrecto.

Para repetir la conversión, mantener activo el mismo laboratorio con SAB_QA_CONTAINER y los compilados temporales. El ensayo de generación abre primero la ruta del inventario y luego la cotización creada en esta sesión.

~~~bash
printf '%s\n' '["/purchase-quotations/create",200,true,true,true]' > "$tools/quote58.jsonl"
printf '%s\n' '["/purchase-orders/generate/1",200,true,true,true]' > "$tools/generate58.jsonl"
printf '%s\n' '["/purchase-orders/create",200,true,true,true]' > "$tools/order58.jsonl"
export SAB_QUERY_TEST=1
SAB_BUY_QUOTE_TEST=1 SAB_SWEEP="$tools/quote58.jsonl" node tests/Browser/sab-pwa.cjs > "$tools/quote58.log" 2>&1
source_id=$(python3 -c 'import json,sys; print(next(json.loads(line[6:])["query"]["id"] for line in open(sys.argv[1]) if line.startswith("SWEEP ")))' "$tools/quote58.log")
SAB_FROM_QUOTE="$source_id" SAB_BUY_ORDER_TEST=1 SAB_SWEEP="$tools/generate58.jsonl" node tests/Browser/sab-pwa.cjs > "$tools/generate58.log" 2>&1
SAB_BUY_ORDER_TEST=1 SAB_SWEEP="$tools/order58.jsonl" node tests/Browser/sab-pwa.cjs > "$tools/order58.log" 2>&1
~~~

## Relecturas y configuración móvil

Desde el listado de Gastos se registraron 17,25 Bs. Se verificó el documento y el detalle de la misma fila. En Crédito bancario e Ingresos se volvió al listado y se cotejó el registro creado. En configuración móvil se seleccionó el tema oscuro, se leyó desde Laravel, se restauró el azul y se comparó la configuración completa después de cada escritura. Solo un administrador con el permiso de la pantalla puede guardar colores mediante la PWA. Se conservan los demás ajustes de la aplicación. El ensayo incluye rechazo de un tema desconocido y de un color con texto adicional.

~~~bash
printf '%s\n' '["/app/configuration",200,true,true,true]' > "$tools/theme58.jsonl"
SAB_QUERY_TEST=1 SAB_THEME_TEST=1 SAB_SWEEP="$tools/theme58.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/theme58.log" 2>&1
~~~

## Recuento de referencias y operaciones

Se rastrearon las ocho referencias antiguas hasta las vistas que usan los controladores. La matriz identifica el destino comprobado en Chrome y la revisión de código de cada referencia. Las redirecciones se cuentan una sola vez en la ruta de destino. De las 246 rutas se mantienen dos restricciones previstas para el perfil del empleado y 244 vistas admitidas. Quedan 18 filas que mencionan acciones sin guardar, emitir, confirmar, enviar o cobrar. Conviene leer cada fila completa porque la factura estándar también tiene un ensayo de emisión separado. Quedan por verificar variantes fiscales, pagos de compras, movimientos de inventario, integraciones externas y combinaciones de permisos.

La compilación web temporal terminó correctamente. Pasaron la instalación en Chrome bajo Xvfb y la reapertura sin red en ventana independiente con los archivos temporales de la PWA. Las nueve pruebas JavaScript de la PWA y las tres pruebas de cálculo exacto con 13 aserciones pasaron. Los ensayos usaron una base PostgreSQL de laboratorio en una red interna.

## Empresa, borrador de compra y nota de venta

La ficha original de la empresa permitió guardar el nombre comercial de ensayo. Chrome obtuvo la ficha del servidor después del cambio y después de la restauración. Verificó que solo variara el nombre comercial y que el registro final coincidiera con el de partida. El guardado por PWA admite nombre, nombre comercial y título web. Exige la empresa de la sesión, el identificador tributario del registro, el perfil administrador y el permiso de la pantalla. Se descartan los campos de integración y correo.

En Nueva compra, después de elegir al proveedor se probó la búsqueda de productos. Se exige permiso de creación y de proveedores, se toma el almacén de la sucursal de la sesión y se comparten los criterios de búsqueda de órdenes y cotizaciones. Chrome verificó tres variantes de consulta, eligió el artículo sintético y agregó una partida de 50 Bs. El ensayo termina antes del asiento de compra. En Nota de venta se añadió un artículo de 100 Bs, se seleccionaron cliente, consignatario y dirección y se comprobó que persistía la partida en pantalla. La emisión y los movimientos de existencias de ambas operaciones requieren otro ensayo.

~~~bash
printf '%s\n' '["/companies/create",200,true,true,true]' > "$tools/company59.jsonl"
printf '%s\n' '["/purchases/create",200,true,true,true]' > "$tools/purchase60.jsonl"
printf '%s\n' '["/sale-notes/create",200,true,true,true]' > "$tools/note59.jsonl"
SAB_QUERY_TEST=1 SAB_COMPANY_TEST=1 SAB_SWEEP="$tools/company59.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/company59.log" 2>&1
SAB_QUERY_TEST=1 SAB_PURCHASE_DRAFT=1 SAB_SWEEP="$tools/purchase60.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/purchase60.log" 2>&1
SAB_QUERY_TEST=1 SAB_NOTE_DRAFT=1 SAB_BROWSER_CONSIGNED=1 SAB_SWEEP="$tools/note59.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/note59.log" 2>&1
~~~

## Compra de activos fijos y liquidación de compra

En Activos fijos el primer arranque de la nueva muestra falló por la unidad NIU ausente en el catálogo de ensayo. La muestra toma la unidad de un artículo ya existente en esa instalación. Chrome buscó un proveedor, encontró el activo, agregó una unidad por 50 Bs, abrió la confirmación del formulario y volvió a consultar el registro creado. Coincidieron número, cantidad, precio y total. El registro se guardó en el laboratorio aislado y se consultó desde la sucursal de la sesión.

La consulta del comprobante devuelve al diálogo los campos necesarios y verifica la empresa, el establecimiento, el usuario y el proveedor. El alta aplica el cálculo original de compras en la misma transacción y compara el total enviado con el resultado del servidor. Se rechazaron nueve alteraciones de la carga, entre ellas la selección de otra sucursal, el cambio de cantidad conservando el total anterior y la sustitución del activo. El alcance probado es el alta sin pagos, con un activo de la muestra. Quedan por ensayar la edición, los descuentos y la operación en otra moneda.

En Liquidación de compra, el formulario original encontró al proveedor local y agregó un artículo consultado por código. La prueba cotejó la partida de 50 Bs antes del guardado. Compras y Liquidación comparten el buscador con permiso por formulario. El permiso exclusivo de Liquidación requiere un ensayo adicional en un usuario que carezca de Compras.

~~~bash
printf '%s\n' '["/fixed-asset/purchases/create",200,true,true,true]' > "$tools/asset61.jsonl"
printf '%s\n' '["/purchase-settlements/create",200,true,true,true]' > "$tools/settle60.jsonl"
SAB_QUERY_TEST=1 SAB_PURCHASE_DRAFT=1 SAB_ASSET_SAVE=1 SAB_ASSET_NUMBER=6002 SAB_SWEEP="$tools/asset61.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/asset61.log" 2>&1
SAB_QUERY_TEST=1 SAB_PURCHASE_DRAFT=1 SAB_SWEEP="$tools/settle60.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/settle60.log" 2>&1
~~~

## Regresión local

La prueba HTTP inicial de Empresa recibió 403 al solicitar la ficha con una cuenta que carecía del permiso. Se conservó el rechazo y se añadió al usuario de ensayo el nivel de Empresa para la prueba positiva. La suite pasó con 5943 aserciones. El vendedor, el identificador de otra empresa y el número fiscal distinto quedaron bloqueados. La matriz conserva 19 filas con al menos una acción sin guardar, emitir, confirmar, enviar o cobrar. La cifra describe ensayos parciales y debe leerse junto a la acción concreta que aparece en cada fila.

## Catálogo de activos fijos

Se creó un activo temporal desde el botón Nuevo del listado original. Se abrió por su identificador, se cambió el nombre, se verificó la fila modificada y se eliminó solo el artículo de ensayo. Antes y después, la consulta por nombre completo del activo de referencia devolvió una fila. En el historial de compras, el filtro sin resultados recuperó las cuatro filas del laboratorio al limpiarlo. El primer ensayo de ambos listados se quedó esperando el botón Buscar de los informes. La ejecución válida usa el filtro incorporado de las tablas y el ensayo específico del catálogo.

~~~bash
printf '%s\n' '["/fixed-asset/items",200,true,true,true]' > "$tools/catalog62.jsonl"
SAB_QUERY_TEST=1 SAB_FILTERS=1 SAB_PURCHASE_DRAFT=1 SAB_ASSET_CATALOG=1 SAB_SWEEP="$tools/catalog62.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/catalog62.log" 2>&1
~~~

La prueba de acceso HTTP pasó con 5983 aserciones antes del guardado de notas de venta. Incluye el rechazo al intentar registrar, consultar, eliminar artículos o guardar compras de activo fijo con el perfil de vendedor de prueba.

## Nota de venta al contado en la PWA

La prueba de Chrome en esta PC pasó por el formulario Vue original. Se seleccionaron cliente, artículo, consignatario y dirección de ensayo. Se registró una nota por 100 Bs, se verificó su correlativo contra una segunda consulta y se confirmó la asociación a la caja abierta. El archivo A4 respondió con cabecera PDF y contenía el producto de ensayo según pdftotext. La ventana original mostró el comprobante mediante una dirección temporal en memoria. La consulta de datos y la del PDF devolvieron Cache-Control con no-store.

La primera ejecución encontró el guardado bloqueado con HTTP 403. Al habilitarlo aparecieron consultas de catálogo con 403 y la vista previa hacía peticiones a una dirección nula. Se corrigió la carga en el diálogo original, que espera la ficha, solicita el PDF con la sesión de la ventana y libera cada URL temporal al cerrar o destruir el componente. La prueba de formato inválido se movió al grupo de solicitudes negativas del laboratorio porque su 404 esperado se contabilizaba como fallo de navegación. El último ensayo no registró incidencias de pantalla.

La nota nueva se limita al actor de la sesión y su establecimiento, caja abierta y serie habilitada para el tipo de nota. La política fiscal se aplica antes de crear la nota. El servidor coteja el cliente, el consignatario, el almacén y el artículo. Antes de confirmar la transacción se compara el importe con los cálculos exactos de SAB, se exige saldo pendiente cero y se verifica el vínculo de caja de la misma operación. La confirmación posterior requiere ese vínculo. La ficha y el PDF requieren la sucursal y el emisor de la sesión.

El ensayo rechazó 14 variantes de escritura. Incluyen otra sucursal, una serie ajena, otro tipo de comprobante, otra partida, un destino de pago ajeno, un adjunto, ausencia de pagos y un total de 101 Bs para la partida de 100 Bs. También se rechazaron un formato de impresión no admitido y una consulta por identificador inexistente. En PostgreSQL temporal, la última nota de la serie de pruebas tuvo una partida de una unidad, un solo pago de 100 Bs, un vínculo de caja y un movimiento de inventario. Las ocho ejecuciones con alta generaron ocho notas de ensayo, además de la fila inicial de referencia. Las primeras ejecuciones usaban una versión anterior del control de caja y de la vista previa. Se comprobó el último guardado con todos los controles activos.

El caso cubre una nota directa al contado con destino caja, un producto y un cliente de la muestra. Para crédito, pedidos de origen, otros establecimientos, lotes, cobros bancarios, divisas, cambios de serie o anulaciones se requieren pruebas adicionales. No se utilizó envío de correo, mensajería ni impresión física en este ensayo. La batería de contrato fiscal, resolución, plantillas PDF y cálculos exactos pasó con 39 pruebas y 726 aserciones en el laboratorio.

~~~bash
printf '%s\n' '["/sale-notes/create",200,true,true,true]' > "$tools/note64.jsonl"
SAB_BROWSER_CONSIGNED=1 SAB_QUERY_TEST=1 SAB_NOTE_SAVE=1 SAB_SWEEP="$tools/note64.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/note64.log" 2>&1
~~~

## Repetición de las comprobaciones del catálogo de activos

En el ensayo combinado se incluyeron los filtros antes del alta, la edición y la eliminación del artículo temporal. La búsqueda del artículo de referencia siguió dando un resultado al terminar. Para los dos listados usar el modo de filtro sin activar en ellos el buscador de los informes.

~~~bash
printf '%s\n' '["/fixed-asset/items",200,true,true,true]' '["/fixed-asset/purchases",200,true,true,true]' > "$tools/lists61.jsonl"
SAB_FILTERS=1 SAB_PURCHASE_DRAFT=1 SAB_SWEEP="$tools/lists61.jsonl" bash tests/Browser/sab-modules.sh --pwa > "$tools/lists61.log" 2>&1
~~~

## Última comprobación de documentos y caja

La respuesta A4 se verificó desde el cuadro de diálogo. Se solicitaron además los formatos A5 y los tickets de 80 y 58 mm con la misma sesión privada. Se comprobó el tipo PDF, la presencia del producto de ensayo en el texto y la directiva de caché privada en cada formato. La comparación literal del primer ensayo falló durante la lectura de los PDF adicionales. La repetición normalizó los espacios y los guiones y pasó para los cuatro archivos. Esta comprobación acredita los PDF y la asignación local del A4 al visor de la PWA. Falta comparar las cuatro presentaciones en papel.

El laboratorio web compiló en 47,59 segundos en un directorio temporal. El último ensayo de la ruta de notas pasó con una emisión de 100 Bs y los 16 rechazos previstos. La regresión HTTP de la PWA pasó con 5983 aserciones después de habilitar el comprobante de venta y el control del enlace de caja. El inventario incluye 18 filas con operaciones parciales. La página de la nota ya tiene evidencia de emisión y cobro. Los 403 de las dos páginas externas del perfil de empleado se conservan en la matriz.


## Pruebas ampliadas de documentos, inventario y configuración

Desde las vistas originales de Compras se guardó un comprobante de 50 Bs, se obtuvo el PDF A4 y se editó la observación conservando la partida y el total. En Órdenes de entrega se probaron el alta directa, la generación desde cotización y la generación desde pedido. En cada caso se consultó el registro creado y se reenvió la misma operación. Se utilizó el motivo 22 y transporte público. Molino registró el consumo de 12 unidades y la producción de diez.

En Hotel se añadió un consumo pendiente de 100 Bs y se comprobó tras recargar. En un ensayo independiente se cerró la habitación por 232 Bs, con nota de venta, estancia finalizada y un único vínculo con caja. El reintento devolvió el mismo documento. Las dos pruebas usan bases independientes. El importe del cierre corresponde a la estancia del segundo ensayo.

En Tienda se guardó y releyó la configuración con generación automática desactivada. Se creó, modificó y eliminó un webhook inactivo de un dominio de prueba. Se programó y eliminó una tarea de estadísticas antes de su ejecución. Se ensayaron cambios reversibles del giro, la apariencia, las plantillas y el ticket. Para la vista previa de entrega se exigieron la hoja de estilo, la plantilla de entrega y la imagen del formato. La plantilla estática generó un PDF con origen, destino y peso. La personalizada del laboratorio solo disponía de factura.

La factura sintética FF01-100 recibió una nota de crédito y una de débito de 1,25 Bs cada una. Chrome confirmó el identificador y el importe al consultar la factura afectada. Cada formulario rechazó siete solicitudes manipuladas. Ante una repetición con la misma clave devolvió el identificador original. El ensayo quedó limitado a formato libre local y caja abierta.

Para Contingencias se añadió al laboratorio la serie 0071. Se confirmó una factura de 100 Bs, su número, el vínculo con caja, seis denegaciones y un reenvío con HTTP 409. En la PWA, la serie de contingencia exige permisos del formulario de venta y de Contingencias. El perfil con acceso exclusivo a Contingencias conserva los catálogos de consulta. El formulario alternativo Tensu permite buscar y elegir cliente. El método `submit()` de la web original termina en `return false` antes del envío, en `resources/js/views/tenant/documents/invoicetensu.vue`. La factura ordinaria se emitió desde `/documents/create`.

### Repetición de los recorridos adicionales

Usar el entorno temporal de la sección de pruebas locales. Cada invocación del laboratorio inicializa sus propios datos. Las notas de crédito y débito deben consolidarse con los dos registros de Chrome. La bandera de consulta selecciona los controles y cada opción de escritura activa únicamente su ensayo.

```bash
ensayo() {
    local nombre=$1 ruta=$2
    shift 2
    printf '["%s",200,true,true,true]\n' "$ruta" > "$tools/$nombre.jsonl"
    env SAB_QUERY_TEST=1 SAB_SWEEP="$tools/$nombre.jsonl" "$@" bash tests/Browser/sab-modules.sh --pwa >"$tools/$nombre.log" 2>&1
}
ensayo credito /documents/note/1 SAB_FISCAL_NOTE_TEST=1
ensayo debito /documents/note/1 SAB_FISCAL_NOTE_TEST=1 SAB_DEBIT_TEST=1
ensayo contingencia /contingencies/create SAB_FORM_INVOICE=1
ensayo compras /purchases/create SAB_PURCHASE_SAVE=1
ensayo entrega /dispatches/create SAB_DELIVERY_TEST=1
ensayo entrega-cotizacion /dispatches/create_new/quotation/1 SAB_DELIVERY_TEST=1
ensayo entrega-pedido /order-forms/dispatch-create/1 SAB_DELIVERY_TEST=1
ensayo tienda /mi_tienda_pe SAB_SHOP_TEST=1
ensayo webhook /configurations/webhooks SAB_WEBHOOK_TEST=1
ensayo tarea /tasks SAB_TASK_TEST=1
ensayo preimpreso /configurations/pdf_preprinted_templates SAB_TEMPLATE_TEST=1
ensayo molino /mill-production/create SAB_MILL_TEST=1
ensayo consumo /hotels/reception/1/rent/products SAB_HOTEL_ITEM_TEST=1
ensayo cierre /hotels/reception/1/rent/checkout SAB_HOTEL_CLOSE_TEST=1
```

Al regenerar la matriz, incluir los ficheros de ensayos adicionales en `--chrome` después del recorrido general. Conservar los resultados de los formularios alternativos y las selecciones previas que el consolidador combina con la emisión.

### Controles locales finales

Una consulta de solo lectura en PostgreSQL de ensayo confirmó la factura 0071-1 de 100 Bs y las notas FC01-100 y FD01-100 de 1,25 Bs, ambas sobre el documento 1. Cada registro tuvo una sola relación con caja después del reenvío. El laboratorio asigna series de prueba y se elimina al terminar.

Los módulos sin ruta directa se pueden localizar filtrando la columna `estado_fase_4`. Contabilidad dispone de su propia aplicación. ExtraServices, Marketplace y MultiUser usan la sesión central. Template redirige a Avanzado. MercadoPago, Padron y QrChatBuho conservan plantillas iniciales sin ruta activa. Company, WhatsAppApi y WhatsAppBot se documentan mediante sus referencias de servicio o de pruebas web previas. La tienda pública, los perfiles de cliente y las vistas centrales conservan el flujo de autenticación web que les corresponde.

En Ubuntu se repitieron la instalación en un perfil temporal de Chrome, el arranque en ventana independiente sin red y la recarga servida por el service worker. El perfil se retiró al cerrar. Las comprobaciones de interfaces privadas se realizaron con conexión al servidor local aislado. Pasaron 28 pruebas de JavaScript y 73 de PHPUnit sobre nombres de documentos, presentación y numeración de series, con 761 aserciones. Se comprobó la sintaxis de 136 ficheros PHP de trabajo, el guion de Chrome y el formato de los cambios seguidos por Git.

```bash
node --test tests/js/sab-pwa.test.mjs tests/js/dispatch-invoice-receipts.test.cjs tests/js/empty-series-display.test.cjs
vendor/bin/phpunit --do-not-cache-result --filter 'DeliveryOrderNamingContractTest|DocumentNumberDisplayTest|DocumentFileNameTest|SeriesNumberingTest' tests/Unit
node --check tests/Browser/sab-pwa.cjs
git diff --check
```

La regresión HTTP de cierre pasó con 6.240 aserciones en 3 min 21 s. En los intentos anteriores se corrigieron las expectativas del catálogo de preimpresos y de los permisos de Hotel. Se separaron la sucursal ajena (403), el cuerpo incompleto (422) y la estancia inexistente con cuerpo válido (404). El cierre requiere además el permiso de notas de venta y devolvió 403 al perfil restringido. Las pruebas se ejecutaron en la carpeta principal sobre `develop` con las compilaciones temporales.
