# Navegación entre módulos en la PWA de SAB

## Prueba con Benaía local

En la rama `develop` de esta PC, abrir [SAB instalada](http://benahia.localhost/sab-pwa/) y comparar con [la web de la empresa](http://benahia.localhost/login). La sesión de la PWA se abre por separado. Para activar una actualización pendiente hay que cerrar las ventanas de la PWA y las pestañas de la misma aplicación y abrirla otra vez.

En Chrome en Ubuntu, con inicio de sesión manual y las opciones autorizadas de la empresa, se recorrieron estos destinos. La prueba se limitó a navegar y medir respuestas. Los importes, identificadores personales, credenciales y datos de los registros quedan fuera del informe.

| Destino | Bytes del mensaje de navegación | Nuevas solicitudes de archivos de la compilación fuera del service worker |
|---|---:|---:|
| Productos | 9.551 | 2 |
| Clientes | 8.514 | 1 |
| Productos, segunda visita | 9.551 | 0 |
| Panel | 9.633 | 0 |

En los cuatro cambios el servidor devolvió JSON con el permiso de la ventana y protección `no-store`. Se mantuvo el mismo marco y se encontró contenido en el área principal. Se inspeccionaron 55 recursos de la compilación en la caché pública. La medida de bytes corresponde al cuerpo descomprimido de la respuesta de navegación. Las consultas de tablas, filtros y saldos se miden por separado. El número de peticiones fuera del trabajador incluye respuestas potencialmente atendidas por la caché HTTP normal del navegador.

### Siete pantallas con diseño propio

En Chrome, con la cuenta de Benaía local, se hizo el recorrido Productos → POS → POS a pantalla completa → POS → Productos. Se mantuvo el elemento original del POS. Se abrió el editor de etiquetas y el detalle de un producto de la empresa, y en cada caso se volvió al listado. La navegación devolvió JSON privado y conservó el marco de SAB. La comprobación usó la sesión que abrió el usuario y se limitó a montar las vistas, consultar datos y volver.

| Pantalla | Ruta | Benaía local | Empresa de ensayo |
|---|---|---|---|
| POS en pantalla completa | `/pos?fullscreen=1` | Abrió y volvió | Misma instancia al alternar |
| Carta del restaurante | `/lista` | HTTP 403 | Carta visible y regreso |
| Consulta de comprobantes | `/search` | HTTP 404 | Formulario, tablas y regreso |
| Plan de suscripción | `/full_suscription/plans/{id}` | HTTP 403 en el listado de planes | Plan activo de ensayo y regreso |
| Editor de etiquetas | `/item-editor-tag` | Abrió y volvió | Lienzo y bibliotecas disponibles |
| Detalle de producto | `/items/show-item-detail/{id}` | Abrió y volvió | Pestañas y regreso |
| Aplicación móvil | `/live-app` | HTTP 403 | Formulario original y regreso |

La sesión de Benaía recibió un 403 al consultar la carta, el listado de planes y la aplicación móvil. La búsqueda depende de tenant.public_document_search_enabled en routes/web.php. El servidor local respondió 404. Se conservaron las autorizaciones y la configuración de la empresa. Las pruebas de esas cuatro pantallas se hicieron con permisos y datos sintéticos en la instalación temporal. La prueba de POS verificó el montaje y el retorno sin emitir una venta ni hacer un cobro.

En el laboratorio, Chrome verificó las siete pantallas en el mismo documento de SAB. Al pulsar «Volver a SAB» se recuperaron el menú y la cabecera. La prueba de POS conservó el mismo nodo al alternar ambos modos. La prueba de LiveApp comprobó la entrada de correo en el formulario original. Su sesión es independiente y su almacenamiento reside en memoria dentro de un marco aislado. En una prueba de navegador separada se interceptó la solicitud de acceso al origen de ensayo antes de enviarla. La autenticación completa de LiveApp queda pendiente.

## Comportamiento

El menú permanece visible durante la transición. SAB vuelve inerte la pantalla anterior y muestra «Cargando…». Prepara los componentes Vue registrados, espera sus importaciones y estilos y cambia la vista en el siguiente ciclo de pintura. Un cambio de navegación cancela el anterior. Las pantallas independientes aplican sus estilos mientras están activas. Al volver se recupera la estructura anterior. Ante una versión antigua o una estructura incompatible, la PWA prepara el documento completo detrás de la vista activa.

El servidor sigue validando sesión, empresa, sucursal, ruta y permiso de módulo en cada lectura. Blade usa la sección autorizada para entregar nombres del registro de Vue, parámetros y, si existen, contenedores y enlaces de la vista. El navegador interpreta los valores JSON y reutiliza los componentes originales. Una respuesta de módulo contiene datos privados y no se guarda en Cache Storage. La aplicación conserva el trabajo de navegación únicamente en memoria durante la sesión. Alternar los dos tamaños del POS conserva la instancia, su carrito y su estado. El cambio a otro módulo destruye la instancia anterior, retira los eventos del componente, crea un estado de Vuex nuevo y activa las hojas de estilo en el mismo orden que la web. La portada valida la identidad del panel de bienvenida antes de reutilizar las acciones que dependen del usuario.

El trabajador conserva solo la interfaz pública y los archivos públicos publicados con hash y verificación de integridad. Los recursos de la aplicación web se descargan bajo demanda. Al actualizar, cambia la versión de caché en función de las huellas de ambas compilaciones. Si se pierde la red se retira la ventana privada. Al reconectar se exige acceso válido. Ningún formulario privado opera sin servidor.

## Cobertura actual y recorrido anterior

El [inventario de transiciones](sab_pwa_transiciones.csv) reúne las 237 respuestas compactas del recorrido previo y las siete rutas verificadas en esta ampliación. Las 244 admiten datos de navegación con una sesión y estructura compatibles. Las siete filas actualizadas contienen el tamaño del mensaje JSON de ensayo y el resultado de la ida y vuelta. El recorrido histórico de 244 rutas se conserva más abajo. Al cambiar de permisos o de versión, SAB puede pedir al servidor una nueva estructura autorizada.

La navegación de Chrome comprueba el montaje y la actividad inicial de las pantallas. La [matriz funcional](sab_pwa_fase_4_rutas.csv) registra por separado qué operaciones se probaron previamente en cada ruta. Las aplicaciones que ya tenían PWA propia conservan sus ámbitos. Las siete rutas con diseño propio son el detalle de plan, el editor de etiquetas, el detalle de un producto, la carta, la aplicación de transmisión, el POS en pantalla completa y la consulta independiente. Se conserva el diseño original de cada una.

## Comprobaciones reproducibles

Usar la rama de desarrollo y los directorios de compilación aprobados de la fase 4. El orden importa porque Vite genera la lista de estilos y la PWA calcula la integridad de los archivos originales de la web.

```bash
npm run build
npm run build:sab-pwa
export SAB_TEST_WEB_BUILD="$PWD/public/build" SAB_TEST_PWA_BUILD="$PWD/public/sab-pwa"
node --test tests/js/sab-pwa.test.mjs
vendor/bin/phpunit --do-not-cache-result tests/Unit/SabPwaModuleTest.php
bash tests/Browser/sab-modules.sh --pwa-http
SAB_MODULE_NAVIGATION=1 bash tests/Browser/sab-modules.sh --pwa
SAB_MODULE_NAVIGATION=1 SAB_STANDALONE=1 bash tests/Browser/sab-modules.sh --pwa
bash tests/Browser/sab-modules.sh --pwa
xvfb-run -a node tests/Browser/sab-pwa-install.cjs
```

La prueba de navegación usa datos sintéticos y una respuesta demorada para comprobar que el panel sigue pintado y bloqueado. Recarga Productos después de Clientes y de Usuarios, comprueba que la tabla de Usuarios ya no responde a los eventos de Productos y corta la conexión. La prueba del navegador también compara el menú y la secuencia exacta de enlaces CSS con la web original en Panel y Productos, verifica descargas privadas, cambios de catálogo de prueba, sesión y bloqueo. Se instaló SAB en un perfil descartable y se volvió a abrir la pantalla de acceso sin red en ventana independiente. En el laboratorio HTTP se completaron 6.240 aserciones. La prueba nativa en Windows requiere una PC con Windows.


## Recorrido continuo inicial en Chrome

Antes de integrar las siete pantallas, el recorrido abrió las **244 rutas** del empleado de ensayo. En orden de inventario se conservaron el documento y el menú en **231 cambios**. Se reemplazó el documento 13 veces. Siete correspondieron a diseños independientes y seis al retorno al menú general. Al volver desde un diseño independiente se vuelve a inicializar el marco autorizado. La primera visita tras iniciar sesión también inicializa el marco. Las respuestas de módulos pueden incluir parámetros, permisos y metadatos de presentación. El costo en red de las tablas y de los cálculos del negocio depende de los datos de la empresa.

La comparación detectó tres problemas. Al salir del Panel quedaba activa una hoja de estilo suya. Las pantallas de suscripciones compartían la tabla del módulo anterior. La edición de un pedido iniciaba una consulta de la tasa del día que podía completar después de cargar las partidas guardadas. Se recuperó el orden de estilos original, se aislaron los eventos y el estado de las vistas y se conservó la tasa guardada al iniciar la edición.

Se repitió el recorrido de 244 pantallas después del ajuste del estado. La edición del pedido fue la única incidencia en ese segundo recorrido. Tras la corrección, se repitió en 21 aperturas de control sin incidencias y una comprobación adicional en el navegador desde la web y desde el paso por Listado, Crear y luego Editar. La cuenta de la empresa local se utilizó para medir navegación y caché tras un inicio de sesión manual, antes de los últimos ajustes de estilos, estado y pedidos. Las pruebas de registro, edición y eliminación con la nueva navegación se hicieron en el laboratorio aislado.

En Chrome para Ubuntu se compararon 110 enlaces de menú en cada pantalla de referencia. Coincidieron las 32 hojas de estilo de Panel y las 37 de Productos en el orden exacto de la web. Pasaron las 44 pruebas de JavaScript y las 75 pruebas PHP con 774 aserciones. También pasaron los ensayos HTTP de 6.240 aserciones en datos sintéticos. Se verificó el cambio de versión, la conservación de la caché de otras aplicaciones, la instalación y el arranque sin red de la ventana independiente. Las pruebas nativas de Windows quedan sujetas a la disponibilidad de ese sistema.

Para repetir la comprobación de montaje en el entorno temporal, convertir la matriz en líneas de entrada y ejecutar el navegador de pruebas con las variables de la fase 4.

```bash
python3 - "$tools/navegacion.jsonl" <<'RUTAS'
import csv, json, sys
with open(sys.argv[1], 'w') as f:
    for row in csv.DictReader(open('docs/sab_pwa_transiciones.csv')):
        print(json.dumps([row['ruta_ensayo'], 200, True, True, row['respuesta_con_menu_compatible'] == 'JSON']), file=f)
RUTAS
SAB_SWEEP="$tools/navegacion.jsonl" bash tests/Browser/sab-modules.sh --pwa >"$tools/recorrido.log" 2>&1
node --test tests/js/order-note-edit-navigation.test.cjs tests/js/exact-note-conversion.test.cjs
```

Al repetir el recorrido, seleccionar las siete rutas mediante las filas con «Ida y vuelta comprobadas». Con SAB_STANDALONE=1 se comprueban además la permanencia del POS y la recuperación del menú al regresar desde cada pantalla.

Cada línea `PWA_NAV` registra si el documento mantuvo su identidad. Las líneas `SWEEP` incluyen contenido visible, fallos y llamadas. El CSV solo incluye las rutas de ensayo, tamaños, modalidades y resultados de montaje. Las operaciones funcionales específicas por módulo se documentan en la fase 4.
