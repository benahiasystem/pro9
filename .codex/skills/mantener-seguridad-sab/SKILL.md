---
name: mantener-seguridad-sab
description: Mantener los controles de seguridad de SAB al crear o modificar autorización tenant, permisos e inicio del vendedor, MultiUser, administración ecommerce, pedidos y pagos, archivos públicos, impresión y webhooks. Usar también para remediar o revisar los hallazgos de la auditoría de seguridad de SAB.
---

# Seguridad de SAB en cambios futuros

## Estado y uso

La auditoría base está en [informes/auditoria_seguridad_pro9.md](../../../informes/auditoria_seguridad_pro9.md), con fecha 2026-09-08 y hallazgos PRO9-SEC-001 a PRO9-SEC-013. Lee las secciones vinculadas al flujo que vas a cambiar. **Son vulnerabilidades detectadas, no correcciones implementadas.** Comprueba el estado actual antes de dar cualquiera por resuelta.

Esta skill establece requisitos para los cambios autorizados en SAB. No autoriza corregir componentes ajenos, migrar datos, rotar claves ni desactivar integraciones por iniciativa propia. Si una revisión detecta un problema fuera del cambio solicitado, documéntalo. Para cambios de negocio ordinarios, aplica los invariantes relevantes sin convertir toda tarea en una auditoría integral.

## Resolver identidad y autorización en servidor — 001, 003, 004, 008, 012, 013

- Distingue visitante, cliente del guard ecommerce, usuario tenant y administrador del guard admin. Tener ecommerce habilitado en la empresa no autentica ni autoriza al visitante.
- Resuelve el tenant antes de autenticar/consultar modelos tenant. Un ID válido solo identifica un registro; no prueba pertenencia ni permiso.
- Revisa el grupo de rutas, middleware de controlador, FormRequest y políticas de la acción. Las rutas de modules se registran desde sus proveedores; comprobar únicamente routes/web.php deja superficie sin revisar.
- Autoriza cada consulta/mutación sensible en backend. No uses X-Requested-With, request->ajax(), visibilidad de menú o permisos del primer administrador como condición para saltar autorización.
- Separa el cambio de perfil propio de administrar usuarios/roles. No admitas type, permisos, modules/levels o ID de otra cuenta mediante un formulario de perfil.
- No devuelvas api_token, password, hashes o claves privadas en recursos generales ni en respuestas de permiso denegado. UserResource y la respuesta inicial de regenerateToken son puntos históricos que requieren atención.
- Las operaciones administrativas del ecommerce deben exigir identidad administrativa tenant, incluso si comparten prefijo con la tienda pública. Usa campos validados y allowlist propia de cada operación; el fillable de un modelo no reemplaza autorización por campo.
- Pedidos/notas/archivos se resuelven desde el conjunto permitido al solicitante. Para guests legítimos, usa una capacidad específica y verificable, no un ID secuencial ni el guard de empleados.
- Los reportes de caja resuelven el turno en el tenant y comprueban su propietario antes de leer partidas, pagos o construir PDF/XLSX. El administrador puede consultar otras cajas; el vendedor sólo la propia. El generador compartido y el acceso directo a datos de productos aplican `CashLedger::authorize`; una denegación HTTP devuelve 403. Verificar rutas legadas y catálogo, formatos y ausencia de consultas de datos ajenos.
- En Hotel, las vistas y mutaciones de alta, productos, ampliación y checkout comprueban la sucursal de la habitación o estancia en servidor antes de procesar o recuperar una operación. El administrador puede operar entre sucursales; otros usuarios sólo en la propia. La aceptación `ExactHttpAcceptanceTest` verifica 403 y ausencia de notas u órdenes nuevas para una sucursal ajena; esto no acredita las demás rutas de Hotel.
- Mantén CSRF en mutaciones de sesión. Ningún GET debe vaciar tablas, cambiar permisos, procesar pagos o ejecutar mantenimiento. Padrón demo/charges_data son antecedentes concretos.
- Conserva los usos deliberadamente públicos de catálogos y enlaces compartidos, con datos mínimos y autorización por capacidad cuando corresponda; no cierres toda la tienda por exigir auth indiscriminadamente.

## Tránsito MultiUser y aislamiento — 001, 002

Puntos históricos: MultiUserController::changeClient, AutoLoginHelper::getMultiUser/saveLoginRequest/startProcess, rutas multi-users y auto-login.

- La asociación central debe pertenecer al par usuario/tenant solicitante y permitir la dirección elegida. El filtro del listado no protege un POST independiente.
- Antes del canje verifica estado de cuentas, vínculo vigente y destino autorizado.
- Usa un ticket criptográficamente aleatorio, corto en vigencia, de un solo uso y ligado a identidad, origen y destino; exige que la petición lo presente.
- Consume el ticket de forma atómica. No uses una única entrada auto_login_{fqdn} como credencial compartida entre visitantes; has/get/forget separados no garantizan exclusión.
- Evita reutilización de contexto en jobs/procesos persistentes: establecer tenant explícito al trabajar y restaurar/limpiar al salir según el ciclo de vida del framework. No reutilices IDs tenant en modelos centrales sin relación validada.

## Pedidos, precios y pagos — 008, 009, 010

- El servidor calcula total, impuestos, descuentos, envío y moneda desde catálogo y reglas autorizadas. Recalcular precios de líneas sin recalcular total sigue dejando control al navegador.
- No uses precio_culqi, total_discount ni otro total del cliente como importe autorizado. El formulario puede enviarlos para comparación, nunca para decidir el cobro.
- Valida existencia, disponibilidad y cantidades de todas las líneas; no devuelvas sin validar una línea cuyo producto no exista.
- Verifica propietario o capacidad guest antes de aplicar cupones o cambiar referencias documentales.
- Aplicación de descuento y registro de uso deben ser atómicos e idempotentes por pedido/cupón. Restringe repeticiones/concurrencia en la base cuando corresponda.
- PAID por sí solo no vincula un pago a una orden: coteja identificador de transacción, pedido, comercio, importe y moneda contra información del proveedor y la asociación del servidor.
- Enlaces de pago tenant: `publicConfirmPayment` actualmente acepta `paid` del cliente y la pantalla pública lo fuerza a verdadero; no verifica transacción, importe ni moneda con la pasarela. Es un hallazgo pendiente, no una confirmación confiable. Las pasarelas actuales se bloquean para VES y su integración no debe habilitarse ni darse por conciliada sin verificación del proveedor, idempotencia y pruebas aisladas.
- No permitas que external_id del request reemplace orderId confirmado por la pasarela. Vincula cada transacción una sola vez y haz la generación del documento idempotente.
- Respeta las restricciones vigentes de pasarelas/monedas de SAB; una corrección de seguridad no debe habilitar una pasarela que la operación local tiene deshabilitada.
- Prueba pagos con dobles o sandbox configurado, nunca cobrando para demostrar una falla.

El Excel de pagos del listado de comprobantes escribe identificadores, nombres, métodos y referencias como texto explícito, incluidos valores que empiezan por `=`. Verificar con `PaymentWorkbookExportTest` que se conservan como texto al abrir el XLSX y no como fórmulas.

## Claves, uploads, HTML y documentos — 005, 006, 007, 012

- Mantén las claves privadas QZ en servidor. El certificado público es compartible; el material privado no debe entregarse al navegador. Un servicio de firma necesita autorización y alcance de mensaje, no firma arbitraria. Aplicar los perfiles y límites de [impresión del POS](../mantener-impresion-pos-sab/SKILL.md).
- Las cargas administrativas requieren permiso. Aísla almacenamiento por tenant y genera nombres en backend: public/defaults/default_image.* compartido permite sobrescritura entre empresas.
- Decodifica/recodifica imágenes raster y valida extensión/MIME/tamaño. image/* admite SVG; no lo trates como prueba de ausencia de scripts.
- Para SVG o HTML enriquecido requerido por negocio, usa sanitización especializada con allowlist y entrega segura. Un SVG en img y una navegación directa tienen comportamientos distintos; prueba el contexto real.
- Escapa textos simples en Blade/Vue. Para about_us, términos, privacidad y contenido rico, sanitiza antes de confiar en {!! !!} o v-html. El editor visual no es el límite de confianza.
- No leas temp_path suministrado por cliente como URL o ruta libre. Usa referencias de uploads emitidas por el servidor, ligadas a tenant/usuario, con caducidad y directorio permitido. Validar MIME después de file_get_contents no revierte una SSRF ya realizada.
- Para impresión/descarga pública usa un contrato de acceso deliberado, preferentemente capacidad firmada/expirable; mantén autorización y separación por tenant. No uses el ID numérico como secreto.
- La auditoría rechazó una imagen .php bajo la regla probada: no afirmar RCE por upload sin demostrar validación, persistencia y ejecución efectivas.

### Límite de carga de vouchers en Docker

Ante `413 Request Entity Too Large` al cargar un voucher por `/finances/payment-file/upload`, revisar Nginx antes de atribuir el fallo al PNG o al nombre del archivo. `docker/nginx.conf` declara `client_max_body_size 8m`, alineado con el `post_max_size=8M` observado en PHP; sin esa directiva Nginx aplicaba 1 MB y rechazaba un PNG válido de 1,53 MB antes de Laravel. `upload_max_filesize=2M` sigue siendo el límite observado por archivo: 8 MB para la petición no significa 8 MB por archivo ni elimina las validaciones de la aplicación. Revalidar los valores efectivos cuando cambie el entorno.

Validar con `docker exec sab-nginx nginx -t` antes de recargar Nginx al aplicar una corrección autorizada. Probar el archivo original conservando nombre y contenido, sin registrar un pago para probar la carga. Un `419` en un POST sin sesión/CSRF acredita que se superó el bloqueo Nginx, no una carga autenticada exitosa; verificar además el procesamiento de `PaymentFileController::uploadAttached` y distinguir una prueba aislada del controlador de una prueba integral desde el navegador. La corrección de este límite no resuelve los hallazgos de autorización, rutas temporales o almacenamiento descritos arriba y no requiere compilar assets.

## Webhooks y red — 011

- Autoriza administrar suscripciones y consultar entregas.
- Valida el destino completo en el momento de conexión: esquema, puerto, resolución DNS y direcciones IPv4/IPv6. Una regla url no bloquea SSRF.
- Bloquea destinos internos/link-local/loopback salvo allowlist explícita de integración privada administrada fuera del control del usuario tenant. Complementa con restricciones de salida.
- Evita bypass por redirects o cambio DNS; conserva timeout y límite de respuesta. Actualmente SendWebhookJob desactiva redirects y firma el cuerpo: preserva ambos controles.
- No expongas secretos en logs de entregas. Conserva el tenant explícito del job antes de resolver IDs de suscripción/entrega.
- Para webhooks entrantes, verifica autenticidad antes de procesar, evita replay y duplicados; las verificaciones hash_equals existentes no deben desaparecer al refactorizar.

## Dependencias y evidencia

### Documentos y operaciones HKA

- Excepción autorizada de 80MM del 14/10/2026: [contrato](../../../informes/envio_automatico_hka.md). El ticket local de un comprobante vigente sin confirmar no exige control, credenciales o QR HKA; mantiene sesión autenticada, tenant/sucursal y cabeceras privadas, sin HTTP ni escrituras. Después de confirmar conserva los controles fiscales originales. Cambiar `auto_send_hka` exige admin en backend, incluso por AJAX; omitirlo o conservarlo no cambia la preferencia. Esta excepción sustituye sólo los requisitos de confirmación del ticket previo a emisión.

- Autorizar documento dentro del tenant y sucursal antes de preparar, editar, autenticar, transmitir, descargar o renderizar el ticket con QR. El envío fiscal manual exige administrador; consultas, correo y descargas respetan el alcance de sucursal. Los indicadores de acciones de la interfaz no sustituyen autorización en servidor ni protegen accesos directos.
- Mantener autenticadas las rutas web/API `GET documents/{external_id}/download-pdf/{format}`, con allowlist `a4|a5|ticket`. Aplicar autorización antes de autenticar con HKA o renderizar, incluidos los accesos directos y el ticket con proveedor `local`; éste sigue sujeto a emisión confirmada, control e identidad fiscal coherentes y configuración original. Entregar los PDF de este flujo como `application/pdf`, con `Content-Disposition: attachment`, `Cache-Control: private, no-store` y `X-Content-Type-Options: nosniff`. Un GET de descarga no modifica la venta ni el estado fiscal; seguir [distribución HKA](../distribuir-documentos-hka/SKILL.md) para validación y ausencia de fallback.
- Mantener mutaciones HKA en POST autenticados con CSRF para sesión. Validar destinatarios e identificador UUID de solicitud de correo; la repetición no debe producir otra llamada y una misma clave con destinatarios distintos debe rechazarse.
- Aislar claves/versiones de caché por tenant. Publicar sólo diagnósticos y contratos saneados; no exponer JWT, credenciales, payload fiscal completo ni respuesta cruda del proveedor en recursos o logs.
- Probar dos tenants con IDs coincidentes, administrador/vendedor, otra sucursal, concurrencia y ausencia de HTTP cuando la autorización falla. Aplicar [emisión HKA](../emitir-facturas-notas-hka/SKILL.md), [distribución HKA](../distribuir-documentos-hka/SKILL.md) y [persistencia fiscal](../mantener-persistencia-fiscal-venezuela-sab/SKILL.md) para las reglas del flujo.

- Evalúa versiones resueltas del lockfile e instaladas, no solo restricciones del manifiesto. Consulta avisos actuales al remediar.
- Distingue paquete afectado de explotación alcanzable. Los avisos de Vite dev server/Windows no prueban compromiso de PHP; avisos de PhpSpreadsheet IOFactory requieren comprobar control de entrada y reader.
- No uses audit fix forzado ni actualizaciones masivas como sustituto de evaluar compatibilidad Laravel/Hyn/Vue, importación, PDF y pagos.
- No pegues valores secretos en informes, pruebas o prompts. Usa marcadores y documenta únicamente ubicación/tipo cuando sean necesarios.

## Verificación de los cambios

Escoge pruebas de comportamiento proporcionales al flujo modificado. Casos base para autorización: visitante, cliente ecommerce, vendedor y administrador; dos tenants con IDs locales coincidentes; petición normal y AJAX. Para tickets/pagos/cupones agrega caducidad, replay y concurrencia cuando el cambio afecte esos contratos.

Un rechazo debe ocurrir **antes** de guardar, firmar, autenticar o abrir una conexión de red. Comprueba que la operación legítima sigue funcionando. No declares corregido un problema solo por esconder un botón, añadir una palabra al middleware o pasar un test que busca texto en archivos.

Antes de pruebas Laravel con DB, verifica aislamiento de conexiones central/tenant, queues, mail y red: tests/CreatesApplication.php arranca la aplicación. Se pueden validar componentes con Container/Router y dobles en memoria, dejando explícito que no sustituyen una prueba HTTP integral.

Al finalizar una remediación informa el hallazgo abordado, rutas y controles cambiados, pruebas ejecutadas y limitaciones. Marca un hallazgo como resuelto en el informe solo después de verificar su flujo completo; conserva los que sigan pendientes.

- Los enlaces públicos UUID de A4/A5 digitales entregan sólo copias HKA disponibles y validadas; nunca autentican ni descargan de HKA sin sesión autorizada. Mantener el almacenamiento tenant privado, rutas por operación/formato y filename sin separadores. No tomar un PDF local antiguo como original fiscal. Revalidar operación, identidad y alcance antes y después de HTTP.
- Los nombres de `DocumentFileName::visible` y `archiveEntry` son presentación y pueden coincidir entre sucursales. No usarlos como rutas, claves de búsqueda ni prueba de autorización: resolver el documento y su archivo dentro del tenant/sucursal autorizados antes de asignar el nombre de descarga o ZIP. Verificar con `DocumentFileNameTest` la lectura de archivos de sucursales distintas y complementar con las pruebas de autorización del flujo afectado.

## Perfiles fiscales SPE

Seguir [perfiles SPE](../mantener-sujetos-pasivos-especiales-sab/SKILL.md) cuando el cambio afecte esos hechos. Guardar versiones exige usuario tenant administrador y allowlist; `fiscal_profile` no es mass fillable y los POST genéricos empresa/persona lo rechazan. La propuesta es informativa: cobros/retenciones se revalidan bajo bloqueos, con documento autorizado por tenant/sucursal. Una excepción IGTF necesita fundamento, motivo y actor administrativo congelados. El adjunto de retención es privado y pertenece a la factura; no aceptar otra ruta o fichero inexistente. No exponer tokens/credenciales en perfiles/snapshots, DTOs o evidencia pública. Estos controles no declaran resueltos otros hallazgos de la auditoría.

## Soportes y acciones IVA recibida

Aplicar [retenciones IVA recibidas](../mantener-retenciones-iva-recibidas-sab/SKILL.md). Registro/carga requiere `create_payment`, reversión `delete_payment`, o administrador; retry de eliminación usa permiso de reversión. Consultar/descargar exige alcance tenant/sucursal. Los procesos automáticos o clientes ecommerce no reciben esos permisos por poder generar una factura.

`upload-draft` acepta PDF/JPG/PNG hasta 5 MB, emite token por tenant/usuario con 24 horas y consumo único bloqueado. Consumo/limpieza comparten bloqueo; no eliminar soporte vinculado al vencer el token. Descarga autenticada adjunta, sin caché y con `nosniff`, desde la ruta privada autorizada. UUID/datos de otra solicitud o acción produce 409, sin aplicar nuevamente. Recursos públicos ocultan input/hash, payload/contexto de conexión e intento interno; evidencia DEMO no incluye JWT, credenciales ni RIF reales.

En [ISLR recibido](../mantener-retenciones-islr-recibidas-sab/SKILL.md), reutilizar autorización/carga tenant/usuario del ciclo común. Resolver tipo de acciones HKA desde el registro autorizado; no confiar en tax_kind para acceder a otro comprobante. Registro/carga requiere create_payment; reversión/reintento remove, delete_payment/admin. No publicar outbox/payload/contexto/result/JWT; descarga privada usa nombre saneado.

## Autorización de devoluciones y ajustes de notas (13/10/2026)

Los endpoints `documents/{note}/refunds` y `adjustments` resuelven modelos en conexión tenant, autorizan sucursal antes de leer/mutar y cotejan nota/factura/origen. Registro de devolución/reemplazo usa create_payment; reversión y solicitud de ajustes usa delete_payment; admin conserva facultades. Validar cuenta por moneda/sucursal y caja abierta del usuario. UUID/hash impiden reutilización incompatible; FKs y bloqueo empresa→factura→nota→origen serializan efectos. DTOs omiten claves/hash/contextos privados, credenciales y payloads HKA. Ver [contrato y evidencia](../../../informes/notas_credito_debito_hka.md).

- La activación o desactivación de métodos de cobro desde ventas o finanzas y la eliminación de métodos personalizados requieren usuario administrador. La ruta financiera delega en el controlador que valida disponibilidad y clasificación; no permitir activar `unclassified`. `PaymentMethodCreationTest` comprueba rechazo a vendedores y protección de los métodos iniciales.

- Los catálogos de vendedores usados por facturas, notas de venta y cotizaciones, incluidos los diálogos de conversión, no deben devolver `api_token` ni `password`. Conservar los demás campos y la selección de vendedores. Esta protección acotada no corrige automáticamente `UserResource`, `UserCollection` ni otros endpoints fuera de estos catálogos; mantener su hallazgo en la auditoría. No registrar valores de credenciales en evidencias.

En `ProcessGlobalPaymentReport`, resolver el website y seleccionar el tenant antes de consultar o modificar la bandeja; si esa selección falla, propagar la excepción sin escribir en la conexión tenant anterior. Probar el aislamiento con un website inexistente y una bandeja previa.

## Permisos e inicio del vendedor

- En [SellerPermissions](../../../app/Services/SellerPermissions.php) y [form1.vue](../../../resources/js/views/tenant/users/form1.vue), sugerir al alta `dashboard`, los niveles disponibles `pos`, `cash`, `clients` y `sale_notes` y sus padres. Al editar, aplicar la plantilla sólo a petición del operador. Unir las selecciones sin duplicados ni pérdida de extras. Cancelar conserva la cuenta. Validar en servidor al menos un módulo, pertenencia al catálogo de la empresa y cada nivel bajo un módulo seleccionado.
- Para `seller`, [DashboardController](../../../modules/Dashboard/Http/Controllers/DashboardController.php) permite sólo `index` y responde 403 en las demás acciones. Combinar `finance/cash`, `documents/pos` y `documents/sale_notes` con el turno abierto del propio usuario. Sin turno, «Nueva venta» abre caja si tiene permiso y se oculta si carece de él. Sin `dashboard`, redirigir a la primera acción permitida en orden de caja, venta y notas, después a clientes o listado de documentos si corresponde.
- En [SaleNoteController](../../../app/Http/Controllers/Tenant/SaleNoteController.php) limitar las notas del vendedor por creador (`user_id`), incluso en accesos por ID. Asignar la venta a otro vendedor no transfiere el acceso. Para reportes de caja exigir además turno propio, nivel `cash` y `available_cash_report_seller`. Distinguir esa autorización del [cierre de caja](../mantener-arqueo-caja-sab/SKILL.md).
- Verificar `SellerWorkspaceTest` y `tests/js/seller-cash-reconciliation.test.cjs`. Repetir la plantilla dos veces y probar con dos vendedores de distinta asignación y dos empresas aisladas según la [guía](../../../docs/arqueo_y_vendedor_sab.md).
