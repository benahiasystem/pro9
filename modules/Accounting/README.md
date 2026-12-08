# Accounting para SAB

SAB significa Sistema Administrativo Benahia y es la denominación vigente del sistema anfitrión.
La integración usa rutas `/sab`, las clases `SabController` y `SabSourceReader`
y códigos `SAB_*`. Los identificadores de origen y las huellas históricas
conservan sus valores almacenados.

Este módulo contiene la API y el dominio contable de Contabilidad Benahia. Se
ejecuta dentro de SAB: Laravel 10, PHP 8.2, PostgreSQL 17 y conexión Hyn `tenant`.
No incorpora otro servidor Laravel, otra tabla de usuarios ni otro login.

La PWA TypeScript se desarrolla y compila en esta PC, en
`/home/benahia/benahia/pro/contable`. El compilado local para pruebas se instala en
`public/contabilidad`, con historial de navegación servido por este módulo y
service worker limitado a `/contabilidad/`. Los archivos compilados no se
versionan en este repositorio.

## Acceso y datos

El acceso usa el `POST /api/login` existente y su Bearer con `auth:api`. Las
rutas del módulo están en `/api/accounting/v1`. Los permisos pertenecen a cada
libro; las tablas `accounting_*` incluyen organización, empresa y relaciones
compuestas. El segundo factor autoriza operaciones críticas por un plazo
limitado y no sustituye la identidad de SAB.

Los roles son explícitos por empresa. Administrar usuarios y configuración no
concede aprobación ni contabilización. Para asumir también esas funciones hay
que asignar el rol de contador. Los administradores y contadores verifican el
segundo factor antes de consultar datos; las operaciones críticas exigen una
verificación reciente. La revisión separada considera a quien preparó la última
versión, aunque otra persona haya creado el primer borrador.

`SabSourceReader` consulta los documentos del mismo tenant. Reutiliza los
valores exactos de SAB, conserva versiones de origen y detecta recepciones
repetidas. Recibir un documento no lo contabiliza. Las empresas ficticias no
se vinculan a datos reales por defecto.

### Pertenencia histórica del origen (entrega incremental)

Las ventas consultadas y su conteo se delimitan por el RIF conservado en
`documents.issuer.number`, con normalización ASCII y comparación binaria. El
RIF del cliente y la configuración actual de `companies` no prueban quién fue
el emisor de una venta. Un registro sin emisor comprobable no aparece en el
listado ni en su consulta directa. La conciliación excluye ventas ajenas sin
antecedentes propios y conserva evidencia mínima, sin importes ni tercero
actuales, cuando necesita señalar una atribución desconocida o discrepante.
Los pagos sin cabecera acreditada reciben la misma protección.

La observación conserva la evidencia de identidad separada del hash comercial
histórico. Cambiar solamente el emisor también crea otra observación. Recibir,
validar, reutilizar una propuesta, aprobar, contabilizar, vincular antecedentes
de apertura y resolver cambios vuelven a comprobar la pertenencia aplicable.
Los registros anteriores sin esta evidencia necesitan una observación nueva;
no se reescriben ni se certifican retroactivamente. El hash identifica contenido,
no constituye firma electrónica ni validación del RIF ante un organismo.

Las asociaciones de pagos anteriores conservan sus reservas hasta una
desvinculación expresa, aun si el origen deja de estar acreditado. La recuperación
de recibos confirmados, los reversos y la liquidación de obligaciones ya
contabilizadas se comprueban contra sus efectos históricos; una discrepancia
actual no impide regularizarlos.

SAB no conserva en `purchases` la identidad histórica del comprador. La evidencia
lo declara `not_recorded`. Para recibir una compra se usa la acreditación del
libro con revisión humana y soporte privado. La reconstrucción del historial
transaccional anterior a la captura sigue pendiente.

### Revisión privada y acreditación de compras

La revisión utiliza `accounting_purchase_claim_cases`, separada de las facturas
contables. Prepararla no recibe la compra, crea terceros, propone asientos ni
mueve saldos. Requiere un administrador nativo de SAB con funciones
administrativas y contables explícitas en el libro. La creación vuelve a
comprobar permisos y MFA vigente después de los bloqueos de origen.

`GET sab/purchase-reviews/native/{id}` consulta la observación y su versión;
`POST` sobre la misma ruta prepara la revisión con `If-Match`, identidad de
operación, `observation_hash`, motivo y consentimiento. La consulta posterior
es `GET sab/purchase-reviews/{case}`. Conserva cabecera, identidad externa,
partidas e insumos dentro de un alcance declarado y acotado; usa importes
exactos y hashes del JSON arbitrario sin copiar credenciales. Los pagos y las
marcas de actualización independientes no forman parte de esa observación.
Cambiar una partida, proveedor, identidad externa o vínculo invalida una
confirmación basada en la observación anterior.

Los soportes usan `evidence/purchase_claim_case/{case}` y su subruta
`attachments`. Su consulta, carga, descarga y recuperación de recibos exigen
la misma autorización privada; tener permiso ordinario para leer el libro no
abre el expediente. Los metadatos públicos de auditoría no copian su título
ni motivo privados. Una sustitución conserva el soporte anterior y eleva la
versión del expediente.

El registro interno de decisiones distingue `reviewed_claim` de una identidad
de comprador nativa, que sigue sin estar registrada. Conserva caso, soporte,
actor, motivo, consentimiento y operación en una cadena inmutable por compra
y tenant, con reserva global independiente del libro. La acreditación exige
observación actual bloqueada, soporte vigente y bytes verificados, y reserva
capacidad para una revocación posterior medida con la serialización de MySQL.
Revocar usa la evidencia archivada y no exige que sigan disponibles la compra
o el archivo. No elimina ni revierte efectos financieros.

La comprobación de transferencia busca también documentos y asociaciones
anteriores a este registro. Verifica originales y reversos íntegros, auxiliares
revertidos con saldos cero y ambas cadenas de asociaciones de pagos. Un pago
borrado o un saldo cero no liberan una asociación activa. La recuperación de
un recibo confirmado verifica el prefijo conservado y no repite la decisión ni
exige MFA crítico vigente. Los permisos de consulta actuales siguen siendo
obligatorios.

En la PWA, un revisor autorizado abre **SAB → Revisión privada de compras**,
consulta por identificador nativo, prepara el caso, agrega soportes y decide
si acredita o revoca la compra. La pantalla requiere conexión y retira el
contenido privado al cambiar de libro, bloquear la sesión o desconectarse.

La ruta privada `GET sab/purchase-reviews/native/{id}/decisions` devuelve
la versión, la acreditación del libro, su vigencia y el historial propio.
La ruta `POST .../decisions/{accredit|revoke}` exige MFA reciente, versión en
`If-Match`, identidad de operación, motivo y confirmación explícita.

La reserva nativa coordina recepción, asientos, aperturas, liquidaciones y
asociaciones de pagos. Recibir, validar, proponer o contabilizar una compra
exige una acreditación actual del libro. La versión recibida conserva una
referencia verificable de la decisión sin copiar el expediente ni el archivo.
La revocación retira los datos nativos de las consultas ordinarias y la
conciliación actual. Los libros conservan sus documentos, pagos ya aplicados
y recibos anteriores, así como sus vías de corrección y desvinculación.

El orden de bloqueo y el alcance de privacidad se detallan en
[PURCHASE_ACCREDITATION.md](PURCHASE_ACCREDITATION.md).

### Captura de cambios nativos y bandeja privada

La migración `002000` instala la captura desactivada. El comando
`accounting:native-changes activate --hostname=<tenant>` valida la
instalación y crea una época. Al activarse espera las transacciones nativas
que ya habían leído el estado desactivado. El inicio de la época delimita lo
que se observó desde entonces. La conciliación inicial y su vínculo con un
punto de control aún requieren un flujo propio.

Cada escritura de los campos declarados conserva las proyecciones anterior
y posterior en `accounting_native_outbox`, con una revisión por fila.
Esto incluye cabeceras, partidas, notas, cobros, pagos, movimientos,
emisiones y retenciones recibidas. Los importes decimales y fracciones
se conservan como texto exacto. Se proyectan campos JSON acotados y se
guarda la huella de los objetos completos, sin copiar credenciales o
payloads completos de proveedores. El borrado de cabecera conserva también
las partidas y pagos de las cascadas incluidas en el contrato. Las bajas
lógicas conservan su propio estado y requieren interpretación posterior.

`accounting:native-changes publish --hostname=<tenant> --epoch=<uuid>`
entrega lotes dentro del módulo del mismo tenant. La bandeja confirma cada
identidad, su secuencia y su huella en la misma transacción que retira la
fila pendiente. Una transacción que confirma tarde queda disponible para
otro lote aunque su ID sea menor. Se verifica la cola visible y las
revisiones publicadas del lote. La respuesta informa el alcance de esa
verificación.

`accounting:native-changes verify --hostname=<tenant> --epoch=<uuid>`
revisa todo el historial retenido en una lectura consistente. Comprueba
las huellas, las revisiones por fila y la correspondencia entre la cola
pendiente, la evidencia original y la bandeja. Para confrontar el historial
con evidencia conservada fuera de la base, incluye
`--checkpoint-sequence=<secuencia> --checkpoint-hash=<huella>`.
La publicación manual con estos parámetros hace la misma revisión dentro
de la transacción de publicación. La respuesta incluye la versión del perfil
de captura y si ese perfil captura contexto de tesorería. Aplicar la migración
V4 conserva una época V3 activa con su perfil y huellas originales. Mientras
siga activa, sus movimientos nuevos carecen del contexto V4.

Tras publicar toda la cola de una época V3 y guardar su último punto de
control fuera de la base, el operador puede ejecutar

```sh
php artisan accounting:native-changes upgrade-treasury --hostname=<tenant> --epoch=<uuid> --checkpoint-sequence=<secuencia> --checkpoint-hash=<huella>
```

El cambio de perfil requiere un punto de control publicado y confirmación de
que la cola está vacía. PostgreSQL cambia los disparadores y conserva el
recibo de la transición en la misma transacción. El recibo identifica la época,
el corte y ambos perfiles. Conserva la respuesta junto al punto de control
externo. El verificador incluye el recibo y la verificación de recuperación
incluye su huella en los controles externos. Las acreditaciones y las líneas
base mantienen la huella original de la época. Si la época aún no ha
publicado eventos y su cola está vacía, usa `--checkpoint-sequence=0`
sin indicar una huella.

Para una época con publicación programada, añade `--automatic` y usa la
secuencia y la huella iniciales del diario externo. SAB toma el corte
vigente del diario y guarda allí la huella del recibo antes de confirmar
la transacción. La publicación programada y la recuperación exigen que
ambas copias del recibo coincidan. Si se interrumpe la confirmación, el
mismo comando permite confirmar el mismo recibo cuando el corte sigue
vigente.

Un tenant PostgreSQL sin época puede activar el perfil V5 con
`php artisan accounting:native-changes activate --hostname=<tenant> --include-fiscal-taxes`.
V5 añade eventos de inserción, cambio y eliminación del IGTF en
`document_taxes`. Conserva las monedas y el destino del cobro en los eventos
de tesorería existentes. El identificador de transacción permite comprobar
si el cobro, su aplicación derivada y el impuesto se escribieron juntos.
La proyección del impuesto limita el contenido a identificadores, clasificación,
importes y fracciones exactas. El verificador indica la cobertura mediante
`fiscal_tax_changes_captured`.

La opción rechaza una época activa con un perfil anterior. Tras publicar
toda la cola de una época V5, el operador puede verificar un impuesto con
`accounting:native-changes replay-igtf-tax --hostname=<tenant> --epoch=<uuid> --tax-id=<id>`.
El comando reconstruye la secuencia de imágenes hasta el último evento
publicado y distingue una fila vigente, eliminada, reclasificada o sin
continuidad verificable. Si conserva el alta, busca el cobro, su aplicación y
el evento de tesorería de esa misma transacción. Si el impuesto precede a
la captura, usa la línea base sellada durante la activación V5, cuando
la fila estaba clasificada como IGTF en ese momento. Si falta esa evidencia
inicial, queda pendiente de revisión. PostgreSQL bloquea las fuentes antes
de leer y sellar la línea base, en la misma transacción que activa la época.
Guarda la huella `fiscal_tax_baseline.manifest_hash` devuelta al activar. El
comando admite `--fiscal-baseline-hash` para cotejarla, junto con el punto de
control de secuencia y huella del diario de cambios.

La línea base conjunta conserva las imágenes acotadas del cobro, la
aplicación y el movimiento de tesorería, además del impuesto. Incluye la
fracción exacta de base fiscal cuando está presente en el snapshot del
cobro. El replay muestra si los vínculos iniciales coinciden y si el
movimiento acredita el destino registrado en SAB. Ante varias aplicaciones
o movimientos, presenta la evidencia para revisión. Las líneas base
anteriores de solo impuesto conservan su huella original.

Con una línea base conjunta, el replay sigue también las revisiones
publicadas del cobro, la aplicación, sus documentos y el movimiento de
tesorería hasta el último punto publicado. Comprueba las imágenes de cada
revisión y detiene el cotejo si cambia la identidad, se incorpora otro
vínculo o se pierde la continuidad. Un cambio del snapshot del cobro deja
sin acreditar la fracción exacta inicial. Para altas posteriores a la
activación, el replay arranca de las inserciones publicadas del cobro, la
aplicación y el movimiento en su transacción de origen. Verifica las
revisiones de cada fila desde esa semilla, incluidos cambios dentro de la
misma transacción. La proyección de alta conserva la huella del snapshot del
cobro. La fracción `tax_base_exact` queda sin acreditar para esas altas hasta
que exista una proyección versionada de ese operando.

`accounting:native-changes seal-igtf-boundary --hostname=<tenant> --epoch=<uuid>`
sella el instante de observación y el cursor fiscal publicado. Si ya hay
eventos, proporciona también la secuencia y huella externas del último
punto publicado. El sello toma los bloqueos de origen y exige una cola
vacía. Guarda fuera de SAB el recibo devuelto y su `receipt_hash`. En
`replay-igtf-tax`, `--fiscal-boundary-hash=<huella>` limita la reconstrucción
a esa secuencia y verifica su línea base, aunque se publiquen cambios
posteriores.

El recibo incluye la hora UTC y la fecha en Caracas de la observación.
En una conciliación manual, añade la huella en **Vincular punto fiscal**.
La fecha observada debe coincidir con la fecha final del intervalo. El
manifiesto conserva la huella, la hora y la secuencia verificadas. Los
importes siguen reflejando la instantánea de la captura de conciliación.
El reintento y la recuperación exigen la misma huella del envío original.

La publicación programada es opcional. Tras la primera publicación
manual, guarda la secuencia y la huella final en un registro operativo
independiente y ejecuta `accounting:native-changes arm` con el hostname, la
época y esos dos parámetros. El alta comprueba que corresponden al cursor
actual. Configura `ACCOUNTING_NATIVE_CHANGE_SCHEDULE_TARGETS` como un
array JSON de objetos con `hostname`, `epoch`, `sequence`, `hash` y el
`limit` opcional de 1 a 100. Usa los valores iniciales del alta. Habilita
`ACCOUNTING_NATIVE_CHANGE_SCHEDULE_ENABLED=true` en el único servidor
programador designado para cada tenant. Utiliza la modalidad
`publish --automatic` para adelantar manualmente un destino programado.

El programador conserva el último avance confirmado y la intención de
confirmar un lote en el directorio privado
`ACCOUNTING_NATIVE_CHANGE_CHECKPOINT_DIR`. El directorio debe persistir
fuera del ciclo de respaldo y restauración de la base tenant. Una tarea
requiere que exista ese diario y revisa todo el historial retenido antes
de publicar. Tras una interrupción con intención pendiente, la tarea
verifica que ese lote quedó confirmado antes de reanudar. Si falta el
lote, falta el diario o se restaura la base a una versión anterior,
detén la publicación y revisa el último punto comprobado fuera de la
base. Para recuperar un diario perdido hace falta evidencia independiente
de ese último avance. Restaurar juntos la base y el diario a una copia
anterior puede ocultar un retroceso. El costo de cada revisión crece con
el historial retenido.

Los antecedentes de una venta recibida incluyen un extracto de las
cabeceras publicadas para el libro. La consulta `GET
documents/{id}/sab-sales-history` requiere auditoría, el vínculo vigente
con SAB y una versión recibida o reconocida cuya identidad pueda
comprobarse. La identidad se vincula a una huella del identificador externo
conservada en la versión del origen. Para una recepción anterior sin esta
evidencia, la consulta queda disponible con una observación comprobable
recibida y, si hay efectos contabilizados, reconocida mediante conciliación.

Se valida el emisor histórico y la identidad de la venta en cada imagen.
Las imágenes ajenas o de identidad insuficiente quedan reservadas. El
extracto muestra cabeceras publicadas y verifica sus huellas, copias de
origen y enlaces previos de cada fila seleccionada. La periodicidad de
publicación afecta cuándo aparece un cambio. Las cifras conservadas se
muestran como texto decimal y, cuando existe, con su fracción original.
La consulta tiene un máximo de 25 filas visibles, 200 revisiones leídas y
8 MiB de evidencia por página.

El historial se consulta con conexión desde Antecedentes. La evidencia
abarca las cabeceras de ventas capturadas desde la activación. El servidor
y la conexión del tenant quedan vinculados a la época.

La migración `002100` conserva el corte técnico inicial de cabeceras de
ventas. Con la captura activa, usa `accounting:native-changes
baseline-sales --hostname=<tenant> --epoch=<uuid>`. Dentro de una misma
vista consistente se coteja el historial publicado, se toman las
cabeceras y sus últimas revisiones y se sella un manifiesto con páginas,
conteos y huellas. Se conserva la última revisión de cada fila borrada.
La operación admite hasta 3.200 páginas de 32 registros y 1 MiB por
página. La lectura mantiene la vista de InnoDB durante el recorrido y
permite confirmar escrituras simultáneas.

Guarda la huella del manifiesto con la evidencia del respaldo. Comprueba
el corte conservado con `accounting:native-changes verify-baseline-sales
--hostname=<tenant> --epoch=<uuid>`. Ambas acciones aceptan el punto de
control externo del flujo publicado. Si la época aún no tiene
publicaciones, el corte queda con secuencia cero y huella de publicación
vacía. Una captura repetida recupera el corte sellado de esa época.

El checkpoint indica hasta dónde había llegado la publicación. Una
revisión ya presente en el corte puede publicarse después. El comando
`accounting:native-changes replay-sales --hostname=<tenant> --epoch=<uuid>`
comprueba el manifiesto, el prefijo publicado y la continuidad entre
imágenes. Conserva como evidencia las revisiones publicadas que ya estaban
reflejadas y aplica sólo las revisiones siguientes de cada fila. La
reproducción corresponde a la línea base más los eventos publicados.
Un lote puede entregar por separado las filas de una misma transacción.
La fecha contable de apertura se determina en el flujo de migración
contable.

Los cortes manuales y programados sellan la evidencia evaluada de
cabeceras para el RIF y el intervalo del libro. Muestran si la cabecera
coincide, si la publicación está pendiente y si existe una diferencia
que requiere tarea. Las imágenes ajenas o fuera del intervalo quedan
reservadas. Se conservan ventas históricas que salieron del origen sin
sumarlas a las magnitudes del corte. Si SAB reutiliza el identificador
nativo y el externo dentro de la época retenida, el corte señala la
identidad ambigua y reserva su historial. La confirmación posterior de
una tarea de venta evaluada exige la misma línea base e identidad y una
cabecera comprobada.

El corte conserva la última imagen atribuida y una huella de los
cambios publicados evaluados. También identifica revisiones incluidas
en la línea base. La prueba completa recorre el historial retenido y admite
hasta 102.400 identidades de cabecera.

La migración `002200` añade el documento padre de cada imagen para los
cambios individuales de cobros en capturas que aún no se han activado.
Las instalaciones con captura activa conservan la versión de su época.
Los cortes existentes mantienen sus huellas y su evidencia sellada.

Para cambios individuales se comprueba la continuidad desde el alta
publicada del cobro. Cada imagen anterior debe coincidir con la fila,
el RIF y la identidad del documento de la revisión previa. Una
reasignación a otro RIF interrumpe la atribución. Los nuevos cortes
conservan un cobro eliminado en cascada cuando la fila coincide con la
última imagen acreditada desde su alta en la época. Si durante la
época cambió el emisor o la identidad de la venta, la evidencia del
cobro queda reservada.
Las imágenes conservan los decimales y fracciones disponibles. Figuran
fuera de los totales, sin tareas ni efectos contables.

La migración `002300` permite sellar una observación privada con
`accounting:native-changes baseline-sales-payments --hostname=<tenant>
--epoch=<uuid>` después de sellar la línea base de cabeceras. Cada
página conserva las filas de cobro y su documento observado en la
misma lectura, con la revisión presente y el prefijo publicado. Las
filas ausentes con revisión quedan identificadas sin asumir su causa.
El manifiesto contiene su propia hora de observación y la huella de
la línea base de cabeceras. Ambos cortes corresponden a observaciones
independientes.

`accounting:native-changes verify-baseline-sales-payments
--hostname=<tenant> --epoch=<uuid>` comprueba ambas huellas y la
evidencia retenida. El comando devuelve conteos y referencias. Las
imágenes siguen reservadas en las tablas del tenant.

`accounting:native-changes replay-sales-payments --hostname=<tenant>
--epoch=<uuid>` verifica el estado técnico de las filas desde la
observación y el historial publicado. Distingue revisiones ya reflejadas
en la línea base de las aplicadas después. Una cascada exige la misma
imagen de cobro y su documento, y conserva la revisión del cobro. Las
ausencias sin prueba quedan sin verificar. El comando devuelve conteos
y huellas. La comprobación de aplicaciones, caja y banco requiere
evidencia adicional. También queda por ampliar la captura a partidas
y acreditar la pertenencia histórica de compras.

El único enlace en el manejador global de excepciones delega las respuestas de
este prefijo al módulo. Las respuestas de las demás rutas conservan su manejo
existente. Las respuestas contables no se almacenan en caché ni muestran SQL.

## Instalación en un tenant

Con la rama del módulo y las dependencias actuales de SAB disponibles:

```sh
php artisan accounting:install --hostname=DOMINIO_SAB --owner-user=ID_ADMIN
```

El comando exige un tenant existente y un administrador activo de SAB; ejecuta
solo las migraciones de este módulo sobre la conexión `tenant` indicada. No
registra sus migraciones como migraciones globales del sistema. `--demo` exige
un entorno local o de pruebas y `ACCOUNTING_DEMO_MODE=true`.
La opción `--accountant` asigna expresamente la responsabilidad de contador al
propietario. Sin esa opción el propietario conserva las funciones administrativas.

Sirve el compilado desde `public/contabilidad` del mismo SAB que atiende
`/api/accounting/v1`. Conserva la copia instalada hasta verificar el paquete
nuevo. La PC puede abrir e instalar la PWA desde el origen de SAB.
Si accede a SAB por red, usa HTTPS con un certificado válido y conserva el
origen público detrás del proxy. Al terminar TLS en el proxy, conserva el
host público en `Host` y envía el esquema público en `X-Forwarded-Proto`
y el puerto público en `X-Forwarded-Port`. SAB debe reconocer el mismo
origen HTTPS que usa Chrome al autorizar la copia local. El acceso de pruebas en `localhost`
también constituye un contexto seguro. Cambiar el origen web requiere volver
a autorizar el trabajo local desde la nueva dirección.

## Documentos y configuración fiscal

El módulo permite registrar borradores manuales, recibir versiones de documentos
de SAB y validarlos con perfiles y reglas aprobadas por fecha. Conserva la
identidad del tercero, los importes originales, la tasa histórica y sus soportes
en una copia de la validación. No instala alícuotas tributarias predeterminadas.

Las facturas validadas generan propuestas con cuentas elegidas por el contador
y una explicación por línea. Al enviarlas a revisión se comprueba que la partida
por cobrar o pagar coincida con el total, tercero, moneda y tasa validados.
Revalidar retira las aprobaciones pendientes; regenerar una propuesta exige
motivo y conserva la evidencia anterior en auditoría. La contabilización vuelve
a comprobar el estado y la versión del documento de SAB.

Las notas de crédito y débito de venta y compra se preparan desde el documento
validado. Se vinculan con la factura del mismo tercero, tipo de operación y
moneda. Una nota de crédito aplica primero a las deudas de esa factura. El
exceso, dentro del importe que queda por ajustar, se conserva como saldo a
favor y puede compensarse. Una nota de débito crea una deuda adicional vinculada
a la factura. El comprobante conserva la tasa de la nota, los valores históricos
aplicados y la diferencia de cambio. Ambos comprobantes se registran sin
movimiento de caja.

En una nota de venta recibida de SAB, la revisión contrasta el tipo y la factura
afectada con la fila nativa disponible. Para notas de compras o referencias
históricas sin vínculo directo, el contador documenta el soporte de la factura
seleccionada. Las relaciones se comprueban de nuevo antes de contabilizar.
La nota de IGTF de un cobro posterior conserva su revisión fiscal y queda
reservada para el flujo contable del cobro que originó el impuesto.
La captura histórica continua de cambios en la relación de origen permanece
pendiente.

Los registros fiscales disponibles son consultas preliminares separadas por
perfil e incluyen los documentos validados del intervalo. El CSV conserva el
importe esperado y el contabilizado de cada campo, la referencia y fecha del
asiento y el estado de la comprobación del reverso. Los cotejos sin evidencia
se identifican sin convertir importes desconocidos en cero. Las filas de cotejo
sirven como evidencia y quedan fuera de los totales del registro.
Los formatos fiscales definitivos siguen pendientes.

### Retenciones de IVA e ISLR

Desde una factura se puede registrar una previsión o preparar el asiento de un
comprobante efectivo. La previsión queda en el registro fiscal y conserva el
saldo. Tras la aprobación y contabilización del comprobante, el módulo aplica
su importe a la deuda del cliente o proveedor y registra la cuenta fiscal
correspondiente. La retención queda fuera de los movimientos de caja y banco.
El reverso restaura el auxiliar y conserva el vínculo al comprobante original.

Para comprobantes recibidos de SAB, el módulo verifica el estado aplicado,
la factura y los importes exactos de origen. Para el registro documental de
un soporte externo requiere una regla aprobada y vigente para el impuesto y
el sentido, así como el soporte y la facultad de retener. Los comprobantes
emitidos a proveedores se registran a partir de su soporte. La emisión
fiscal queda pendiente en SAB. El ISLR se limita a operaciones no salariales.

El registro incluye previsiones, comprobantes preparados, contabilizados y
reversados. Los importes se conservan en la moneda del comprobante y de la
factura. Una copia firmada permite consultar los registros del intervalo sin
conexión. Preparar, aprobar y contabilizar requieren conexión a SAB. La
reproducción histórica de cambios de las retenciones nativas sigue pendiente.

### IGTF en cobros de SAB

La ficha de la factura o de la nota de débito comercial abre **Cobros con
IGTF**. El módulo verifica el cobro vigente, el registro del impuesto, la
aplicación derivada y el único movimiento de ingreso. El formulario muestra
el principal, el impuesto, el ingreso bruto y los desembolsos de vuelto en sus
monedas de origen. El contador confirma la correspondencia de los destinos con
las cuentas del libro.

Cuando el IGTF pertenece a la factura, su asiento previo contiene el
impuesto. El cobro aplica a esa cuenta por cobrar el principal y el IGTF.
Cuando pertenece a una nota de débito posterior, se requiere la nota validada
con su factura de referencia. El asiento reconoce el IGTF por enterar, salda la
partida fiscal de la nota y aplica el principal al documento cobrado. Las
cuentas de IGTF por enterar usan el auxiliar `igtf_payable`.

La propuesta conserva una sola identidad por cobro de SAB. La revisión y la
contabilización vuelven a cotejar la evidencia. Desde el asiento contabilizado
se pueden revisar los vínculos de caja, principal y aplicación del IGTF. El
reverso contable exige que SAB registre antes el reverso del cobro y de su
aplicación fiscal. La copia local firmada permite consultar el comprobante.
La reconstrucción histórica continua de los cambios en `document_taxes`
permanece pendiente.

### Devoluciones de cobros de SAB

En la ficha de la nota de crédito o en su saldo a favor en Auxiliares se
pueden consultar las devoluciones de principal registradas en SAB. El módulo
coteja la nota, su control fiscal, la factura, el cobro original y la salida
de caja o banco. El contador documenta la correspondencia entre el destino
de esa salida y la cuenta contable.

La devolución aplica el saldo a favor contabilizado por esa nota y registra
una sola salida. Conserva el importe en la moneda pagada, el importe aplicado
en la moneda de la factura y la tasa registrada. Si hay cambio de moneda, el
asiento distingue la diferencia de cambio del redondeo sobre la aplicación.
La identidad de SAB permite recuperar una propuesta existente. Al revisar
y contabilizar se comprueban otra vez la evidencia y el saldo disponible.

El corte de conciliación identifica la devolución y el asiento de la salida.
Cada lado proyecta el desembolso en su fecha y el contramovimiento negativo
en la fecha efectiva de reversión, incluso si corresponden a distintos
períodos. Si SAB ya registró el reverso y todavía falta el asiento al cierre,
el corte genera una tarea de revisión. Si ambos lados están cotejados pero
difieren las fechas del desembolso o del reverso, la tarea conserva ambas
fechas para el evento que cae en el intervalo, tanto para principal como
para IGTF. El cotejo verifica las líneas
contabilizadas y la inversión de sus importes. Los cortes ya publicados
conservan su evidencia. El reverso contable repone
el saldo a favor cuando el origen acredita la reversión en SAB. La copia
firmada permite consultar el asiento y la evidencia del cobro original.
La integración de las devoluciones de IGTF sujetas a un ajuste fiscal
confirmado permanece pendiente.

## Apertura y auxiliares

La apertura concilia los saldos por cuenta con el detalle de clientes y
proveedores. Conserva el importe original, su valor en VES y el antecedente
documental. Prepararla no mueve saldos: se somete al mismo circuito de revisión,
aprobación y contabilización de los comprobantes. Una factura anterior al corte
puede identificar una deuda inicial; no vuelve a reconocer su ingreso o gasto.
Los saldos iniciales de resultados se presentan por separado del resultado del
intervalo consultado.

Cada partida de apertura puede ser una deuda, un saldo a favor o un anticipo.
En clientes, la deuda va al Debe y el saldo a favor o anticipo va al Haber.
En proveedores, la deuda va al Haber y el saldo a favor o anticipo va al Debe.
El control de cuenta compara la suma firmada del detalle y admite saldo cero
cuando hay partidas opuestas. El comprobante conserva cada línea por separado.
Los saldos a favor y anticipos requieren una referencia de soporte propia. Las
facturas anteriores al corte se vinculan desde las deudas y el saldo vinculado
en conjunto debe quedar dentro del importe de la factura.

La API acepta `nature` con `debt`, `credit` o `advance` en cada partida.
Las solicitudes y registros anteriores conservan la interpretación de deuda.
En la plantilla de apertura, `naturaleza_partida` acepta `deuda`,
`saldo_a_favor` y `anticipo`. La celda vacía conserva el tratamiento de deuda.
El auxiliar permite filtrar las tres naturalezas en línea y en la copia
preparada. Los informes y exportaciones al corte presentan por separado las
deudas, los saldos a favor y los anticipos. La revisión de cierre usa los
signos contables para conciliar con el Mayor.

Una apertura contabilizada se corrige desde su comprobante. Indica el motivo y
la referencia del soporte del reverso. Registra el reverso en la fecha original
si el período está abierto, o en una fecha abierta posterior. Si ya hubo
aplicaciones, primero deben quedar reversadas y el reverso de apertura debe
respetar esas fechas. El reverso pasa por revisión, aprobación y contabilización.

El historial de Saldos iniciales enlaza el comprobante original, el reverso y la
apertura de reemplazo. Puedes copiar los saldos anteriores y conciliarlos con
el nuevo corte. Si el reverso tiene otra fecha contable, el reemplazo debe
comenzar desde esa fecha. SAB conserva el corte anterior hasta contabilizar el
reemplazo y exige conciliar los movimientos que queden anteriores al nuevo
inicio. La API permite identificar la apertura que se corrige mediante
`replaces_entry_id`. Los documentos que pasan del saldo histórico a un período
operativo requieren otra validación. Sus importes, soportes y vínculos
anteriores quedan disponibles para auditoría.

Los cobros y pagos parciales distribuyen el valor contable pendiente y separan
la diferencia de cambio. La última aplicación toma el remanente contable exacto.
Cada propuesta conserva la versión del saldo que revisó: si otra operación lo
modifica, debe regenerarse y aprobarse de nuevo. El reverso íntegro restaura los
saldos aplicados y conserva su historia. Las cuentas de clientes y proveedores
requieren estos flujos o una factura; un asiento manual sin detalle no puede
descuadrar el auxiliar.

Desde un saldo a favor o anticipo de apertura puedes preparar una compensación
o una devolución. La compensación aplica el mismo importe original a una deuda
y a un saldo del mismo tercero, auxiliar y moneda. Registra el valor contable
de cada partida y, cuando corresponde, la diferencia de cambio. La devolución
a un cliente registra una salida de caja o banco. Una devolución de un
proveedor registra una entrada. Ambas conservan las partidas y soportes de
origen. Su contabilización y sus reversos requieren conexión y aprobación.

La API acepta `compensation` con `side` y dos aplicaciones. `refund_receivable`
y `refund_payable` usan una cuenta de caja o banco y una aplicación de apertura.
Las fechas deben respetar la contabilización de las partidas y sus aplicaciones
y reversos anteriores. El corte de caja de la conciliación muestra por separado
las devoluciones de apertura. El vínculo de pagos nativos conserva su alcance de
cobros y pagos, y las compensaciones quedan en el auxiliar y su comprobante.

Cada operación requiere soporte, tasas y revisión tributaria documentada.
Las retenciones se aplican desde su registro fiscal. El IGTF se aplica desde el
cobro verificado de SAB.

## Cierre mensual y reapertura

`GET companies/{company}/periods?year=AAAA` lista los períodos. La revisión en
`periods/{id}/review` reconstruye el balance y los auxiliares a la fecha de
corte, considerando las fechas contables de aplicaciones y reversos. Los
controles comparan importes DECIMAL exactos del libro, sin reutilizar los
totales redondeados de presentación. Una diferencia menor que un céntimo
también bloquea el cierre.

No se cierra un mes futuro, un mes con períodos anteriores abiertos desde el
inicio del libro, diferencias de balance o auxiliares, incidencias de origen
abiertas ni comprobantes aprobados pendientes de contabilizar. Los restantes
borradores, documentos pendientes, observaciones fiscales y comprobantes
manuales requieren explicar su tratamiento. Se documentan además la
conciliación de origen, los papeles de trabajo de cajas y bancos y la revisión
fiscal. Esta constancia del contador no certifica por sí sola la integridad de
las integraciones o formatos fiscales aún pendientes.

`POST periods/{id}/close` exige permiso `close`, segundo factor reciente,
`If-Match`, `Idempotency-Key`, `review_token`, motivo, `attestations` y
`exceptions`. La transacción vuelve a calcular la revisión y rechaza un token
anterior a cambios de los datos. El cierre y los flujos del comprobante
comparten el bloqueo de la empresa; la contabilización bloquea además el
período y vuelve a comprobar que está abierto.

Cada cierre conserva en `accounting_period_reviews` el balance de
comprobación, la situación financiera, los resultados, los controles exactos,
las explicaciones y su hash canónico SHA-256. PostgreSQL impide modificar o eliminar
estas revisiones. `periods/{id}/history` lista la historia;
`periods/{id}/history/{review}` devuelve la revisión y su hash para consulta y
descarga JSON. Los informes nuevos identifican las versiones de los períodos
que contribuyen a sus saldos.

`GET periods/{id}/reopening` presenta el alcance antes de confirmar.
`POST periods/{id}/reopen` exige permiso `reopen`, segundo factor, versión,
token, motivo e identidad de operación. Reabre también los cierres mensuales
posteriores, incrementa sus versiones y conserva cada cierre anterior. La PWA
muestra ese alcance y exige su revisión expresa. Los recibos `period.close` y
`period.reopen` permiten resolver una respuesta perdida; estas operaciones no
se incorporan a los envíos locales importables ni se ejecutan sin servidor.

Los períodos de un ejercicio con cierre anual se reabren mediante su conjunto
anual, con reversos revisados; el flujo mensual no lo omite.

## Cierre anual y traslado de saldos

La aceptación en Chrome con el compilado de AWS y el clon PostgreSQL aislado
verificó aprobación independiente, recuperación de una respuesta perdida y
traslado de 750 VES sin duplicación. La reapertura conserva la huella del cierre
y los 25 VES de actividad posterior. Las acciones definitivas quedan bloqueadas
sin conexión.

`GET years/{year}/closing` revisa el ejercicio completo. Comprueba los meses
anteriores, las cuentas, terceros, centros de costo, auxiliares al corte,
documentos e incidencias. Diciembre debe permanecer abierto y enero del
siguiente ejercicio debe poder recibir su apertura. Si hay ejercicios
anteriores con movimientos, su cierre anual se completa primero.

El contador elige la cuenta de patrimonio para incorporar el resultado y
documenta las conciliaciones y excepciones. `POST years/{year}/closing/prepare`
exige versión e identidad de operación, congela la base y prepara comprobantes
de resultado, cierre de saldos y apertura. Conserva cuenta, tercero y centro de
costo; omite las fases sin movimiento y no crea comprobantes de importe cero.
La apertura resume el libro en VES y conserva las partidas originales con su
moneda, tasas e historia. No crea nuevas cuentas por cobrar o pagar. Una
distribución o reclasificación posterior del resultado requiere su propio
ajuste preparado por el contador.

Cada comprobante recorre la revisión y aprobación habituales, con separación
de personas o autocontrol expreso según la política de la empresa. Sus líneas
no se editan individualmente y la API rechaza su contabilización aislada.
`POST year-closings/{id}/post` vuelve a comprobar la base, las versiones y las
aprobaciones. Contabiliza todas las fases dentro de la misma transacción,
comprueba saldos contables nulos al final del ejercicio y cierra diciembre y el
ejercicio. Si falla la apertura, se revierten también las fases anteriores,
los correlativos, las confirmaciones y el cambio de estado del ejercicio.

El Diario, el Mayor y el balance de comprobación incluyen los traslados
controlados. La situación financiera excluye los movimientos de cierre de
saldos y apertura que duplicarían su presentación económica, y lo identifica
en su nota de base. El resultado operativo excluye cierres, aperturas y sus
reversos. La revisión de diciembre conserva los tres informes anteriores al
traslado anual para consultar la posición del ejercicio cerrado.

Un ajuste o cambio de controles posterior a preparar el conjunto invalida su
base. `POST year-closings/{id}/cancel` retira la propuesta con motivo, conserva
sus comprobantes como `withdrawn` y permite preparar otra. No elimina los
antecedentes ni altera comprobantes contabilizados. PostgreSQL protege la base,
propuesta, identidades y snapshots de `accounting_year_closings`.

`POST year-closings/{id}/reopening` prepara reversos de todas las fases y
presenta los períodos mensuales afectados. Si existe otro ejercicio posterior
cerrado, exige reabrirlo primero. Los reversos pueden revisarse y aprobarse con
el ejercicio cerrado; no pueden contabilizarse fuera del conjunto.
`POST year-closings/{id}/reopen` comprueba las versiones y aprobaciones y, en
una sola transacción, abre el ejercicio y sus períodos dependientes y
contabiliza los reversos. Conserva los originales, las revisiones y sus
huellas; no duplica deudas ni la actividad del ejercicio siguiente.

Todas las acciones anuales requieren servidor, permiso y segundo factor
reciente. Contabilizar exige además `post` y reabrir exige `reverse`. Las
confirmaciones propias `year.*` permiten consultar una respuesta perdida;
no forman parte de la cola local importable. `GET year-closings/{id}` consulta
el conjunto, sus versiones, comprobantes y snapshots conservados.

## Trabajo local

La preparación autoriza un dispositivo por empresa y usuario durante un máximo
de 72 horas. Incluye un intervalo configurable de hasta 90 días por defecto,
con comprobantes, documentos, catálogos, perfiles, reglas, tasas e informes
preparados para fechas explícitas. También incorpora el auxiliar actual, incluidas
deudas anteriores al intervalo, con su fecha de preparación e historia de
aplicaciones. El paquete admite hasta 2.000 partidas y 10.000 aplicaciones;
si excede estos límites se rechaza completo, sin presentar un saldo truncado.
Las consultas fuera del alcance requieren
SAB y no sustituyen el intervalo solicitado por otro informe en caché. El navegador cifra la copia y los borradores con
AES-GCM; deriva la clave de una frase local mediante PBKDF2. El Bearer y la
verificación adicional permanecen en memoria. La sincronización vuelve a
comprobar permisos, autorización del dispositivo y versión del borrador.

Sin conexión se permiten consultas preparadas y borradores. La aprobación,
contabilización, reverso y cierre requieren SAB. Un conflicto conserva el
borrador local. La copia preparada tiene límites explícitos de fechas,
comprobantes y tamaño; no representa una réplica completa del servidor.

Las confirmaciones de los envíos se consultan en
`GET companies/{company}/operations/{action}/{key}`. Solo el usuario de esa
empresa que realizó el envío puede recuperarlas. Cancelar con
`POST .../cancel` exige un motivo y conserva una decisión que impide ejecutar
una solicitud tardía con esa identidad. Si SAB ya la confirmó, devuelve su
resultado; no elimina ni revierte la operación recibida.

Los comprobantes y documentos manuales tienen rutas `.../{id}/comparison` y
`.../{id}/resolve`. La decisión exige la versión de SAB revisada en `If-Match`,
una identidad idempotente y un motivo. Conservar SAB archiva la alternativa
local en auditoría sin modificar el registro. Aplicar la alternativa local usa
las validaciones y permisos habituales, crea una versión para revisión y retira
su aprobación. Un cambio posterior a la comparación vuelve a impedir el guardado.
La auditoría conserva la alternativa informada por el cliente y las versiones
autorizadas anteriores y posteriores de SAB. Los asientos definitivos y las
propuestas de apertura y liquidación conservan sus flujos específicos.

Los borradores contables recuperados con varias alternativas se comparan también
antes de tener un registro en SAB. Elegir exige un motivo y prepara otra copia
del borrador con la misma identidad lógica. Las versiones anteriores quedan
como antecedentes de consulta; reutilizarlas prepara otra elección y conserva
la cadena anterior. Una elección local no mueve saldos ni envía operaciones.
Un envío pendiente debe confirmarse o cancelarse antes de elegir otra versión.
El guardado del nuevo borrador, los antecedentes y la decisión es una sola
transacción de IndexedDB: ante falta de espacio o una edición concurrente no se
sustituyen parcialmente las alternativas.

Al sincronizar, el módulo conserva las decisiones informadas por el cliente en
la auditoría de la misma empresa y usuario, con confirmaciones que no permiten
reemplazar su contenido ni aplicarlas a otra entidad. Los importes de los
antecedentes son evidencia informada; el servidor valida y calcula el borrador
que realmente guarda. Si SAB ya conoce esa identidad, se exige comparar con su
versión actual. Elegir no aprueba ni contabiliza. Cada decisión admite hasta
20 alternativas y cada envío hasta 100 decisiones y 2 MB de historial; el límite
se informa sin truncar ni borrar datos. Para documentos manuales incompletos,
el diálogo de recuperación compara campos e importes entre alternativas de la
misma captura. La elección exige un motivo cifrado y las revisiones comparadas.
Si otra pestaña modifica el conjunto, debe volver a revisarse antes de elegir.
Al guardar el documento como borrador en SAB, su auditoría conserva los
motivos y las identidades y revisiones de la captura elegida y sus alternativas.

Los editores de comprobantes y documentos manuales conservan automáticamente
capturas cifradas, incluidos campos incompletos, cuando está desbloqueada la
copia del mismo usuario y empresa. Estas capturas todavía no son documentos
validados ni comprobantes guardados en SAB. Al recuperarlas se conserva la
versión de partida y la identidad del intento de creación. Si otra pestaña
cambia la captura, ambas alternativas permanecen disponibles; el agotamiento de
espacio se informa sin anunciar un guardado ni borrar la versión anterior.
Un documento preparado sin conexión se completa y guarda explícitamente en
SAB después de reconectar.

La interfaz se bloquea tras 15 minutos sin actividad y también admite bloqueo
manual. Coordina la actividad y el bloqueo entre pestañas del mismo usuario.
Oculta las vistas y los diálogos, intenta conservar la captura pendiente y
retira la referencia activa a la clave local. Los campos que aún no pudieron
guardarse permanecen en memoria, ocultos y sin interacción; se advierte de ello
antes de cerrar. El respaldo cifrado sigue disponible desde la pantalla de
bloqueo.

La copia se reabre con su frase. Una sesión conectada vuelve a consultar su
autorización; cuando necesita entrar de nuevo usa la cuenta original de SAB y
su segundo factor. Si existía una copia cifrada, también exige su frase y renueva
el mismo intervalo antes de reanudarla. Una contraseña válida de otro usuario no
abre el trabajo anterior. Las respuestas de operaciones ya enviadas permanecen
pendientes de mostrar hasta desbloquear; el bloqueo no repite su envío.

Con sesión SAB activa, al reconectar o desbloquear el navegador consulta el
estado del dispositivo de la copia. El servidor verifica su titular, empresa
y vigencia sin ampliar el plazo. Una denegación confirmada bloquea la pantalla,
da oportunidad de cifrar la captura del editor y se conserva en el navegador.
La revocación invalida ese dispositivo. Una denegación por vencimiento o
permisos exige preparar una autorización nueva. Los borradores cifrados
siguen disponibles para respaldo. Una sesión abierta solo con la copia
conserva los límites de su última autorización hasta verificarla con SAB.

La aceptación de navegador en el clon aislado comprobó dos perfiles de Chrome
con dispositivos distintos para el mismo usuario y empresa. Revocar el primero
bloquea su copia al reconectar y después de recargar sin red, conservando la
última captura cifrada. El segundo conserva su propia autorización y abre sin
red hasta el vencimiento firmado. Después de simular el vencimiento, la copia
de ese perfil queda bloqueada y la captura permanece cifrada.

La copia guarda el último tiempo efectivo observado y comprueba el vencimiento
con el reloj monotónico mientras está abierta. Un retroceso de más de un minuto
respecto de la última hora guardada exige una autorización nueva de SAB, también
después de reiniciar la PWA. Los borradores cifrados se conservan y pueden
respaldarse mientras la copia está bloqueada. Las copias preparadas antes de
este control requieren una renovación en línea para iniciar su registro
temporal. Con el navegador cerrado, el control depende de la hora del equipo
al volver a abrirlo y de que su almacenamiento local siga intacto.

SAB firma la autorización local con Ed25519. La PWA comprueba la firma al
preparar, restaurar o abrir una copia. La autorización incluye instalación,
origen web, organización, empresa, usuario, dispositivo, emisión, vencimiento,
intervalo, roles y permisos. Cada solicitud de preparación incorpora una
identidad aleatoria que SAB devuelve firmada. El navegador también conserva
la última emisión que aceptó para impedir reutilizar una autorización
anterior. Comprueba la identidad local del dispositivo al abrir la copia.
La firma acredita la autorización. El cifrado protege los datos y
borradores guardados con la frase local. Una copia preparada antes de la firma necesita autorización nueva en
SAB para su uso local. Los respaldos anteriores se recuperan con una
autorización nueva firmada.

En cada instalación, ejecuta `php artisan accounting:workspace-signing-key`
con el usuario de servicio de SAB. El comando prepara una semilla Ed25519 de
32 bytes en un archivo privado y muestra solo la clave pública. Si la semilla
ya existe, la conserva y muestra la misma clave pública. SAB requiere PHP Sodium.
La ruta predeterminada es
`storage/app/accounting/keys/workspace-ed25519.seed`. Puede configurarse con
`ACCOUNTING_WORKSPACE_SIGNING_SEED_FILE`. La compilación PWA recibe solamente
la clave pública Ed25519 de 32 bytes, codificada en base64, en
`VITE_ACCOUNTING_WORKSPACE_PUBLIC_KEY`. Cada instalación de SAB distribuye
su compilación con la clave pública que corresponde a su semilla privada.
El compilador detiene la generación de la PWA si falta la clave pública
o si su representación Base64 no corresponde a 32 bytes.
Antes de reemplazar la copia instalada, verifica el paquete descargado con
`php artisan accounting:verify-pwa-build --path=/ruta/al/compilado`.
El comando coteja la huella de la clave pública del paquete con la semilla local
y comprueba el manifiesto y los archivos de entrada. Ejecutarlo sin
`--path` verifica el compilado que ya está en `public/contabilidad`.
Una rotación requiere publicar la compilación con la clave pública nueva y
renovar las autorizaciones locales. Los archivos de respaldo y borradores
se conservan al renovar.

La recuperación de un respaldo local exige sesión activa en SAB y coincidencia
de empresa y usuario. Renueva la copia de consulta con datos y permisos del
servidor, verifica los datos cifrados y conserva las versiones diferentes de
los borradores existentes. La PWA admite los respaldos de las versiones 1 a 6.
Las versiones de borradores más recientes conservan capturas incompletas,
envíos, elecciones y antecedentes. La reimportación conserva una sola copia de
cada alternativa y mantiene las capturas posteriores.

Con una copia desbloqueada, autorización vigente y coordinación entre pestañas,
el respaldo v6 cifra también las identidades pendientes de revisión de origen,
captura de conciliación, decisión sobre tareas, vínculo de pagos y programación
de conciliaciones. El archivo conserva esas claves para consultar los recibos
en SAB. Las bitácoras aportan metadatos de identificación, acción y versiones
según el tipo de envío. Si la copia está bloqueada o su autorización ya venció,
la descarga de borradores sigue disponible en el formato v5.

La recuperación detecta conflictos de identidad antes de modificar los
borradores. Si la escritura en alguna bitácora falla, **Trabajo local** ofrece
reanudar con una nueva autorización. El navegador conserva el avance cifrado y
reserva las bitácoras de ese usuario y empresa hasta completar la incorporación.
El usuario vuelve a consultar cada recibo pendiente desde el módulo que originó
el envío. La recuperación integral de la base de datos y adjuntos del servidor
se sigue gestionando fuera de este respaldo.

**Trabajo local** permite consultar en línea una identidad conservada aunque el
navegador esté limpio. Selecciona la empresa, el tipo de envío y la identidad
original. SAB devuelve el estado con el usuario activo y ofrece un enlace
cuando puede identificar un comprobante, documento o corte. La consulta usa
el mismo módulo contable. El resumen omite el contenido del envío, el recibo
completo y el motivo de cancelación. Una identidad ausente solo indica que SAB
no encontró un registro con esa cuenta, empresa, acción y clave.

El v6 usa una huella de la instalación que combina la identidad central del
tenant con una clave de ámbito. Conserva la identidad central y configura
`ACCOUNTING_WORKSPACE_BACKUP_SCOPE_KEY` con un valor estable en los nodos que
sirven el mismo tenant. Si la instalación ya emitió respaldos con el valor
predeterminado, conserva ese valor de `APP_KEY` como clave de ámbito antes de
rotar la clave de Laravel. Este ajuste se conserva en el respaldo de
configuración del servidor. IndexedDB retiene la primera huella acreditada
por SAB para ese origen. Las bitácoras anteriores a v6 se adoptan en el origen
que venía atendiendo el mismo tenant. Una reasignación previa del dominio
requiere partir de un perfil limpio, conservando el perfil anterior para su
recuperación en la instalación original.

Las operaciones de cifrado y las respuestas de autorización pendientes conservan
la identidad de la sesión que las inició. El cierre de sesión, cambio de empresa
o bloqueo de pantalla durante la recuperación exigen reanudar desde el ámbito
del propietario original.

## Verificación aislada

`NativeDocumentAttributionTest.php` verifica la evidencia acotada y la identidad
de observación. Los casos `native_attribution` de la suite de conciliación
comprueban el filtro MySQL, cambios solo de emisor, antecedentes legados,
capturas redactadas repetibles, pagos huérfanos, reservas y desvinculación,
liquidación de deudas existentes y apertura pendiente/contabilizada/reversada.
`native_attribution_browser_smoke.cjs` recorre el compilado de AWS y las rutas
reales de SAB con datos ficticios del clon privado: lista, acceso directo,
captura y detalle, escritorio y móvil. No acredita el flujo de compras pendiente.

`phpunit.xml` exige una base PostgreSQL y un host de pruebas específicos antes de
crear o limpiar tablas. No ejecutar esta suite contra una instalación activa.
`http_smoke.py` usa las credenciales ficticias del directorio privado
`.accounting-isolated` y comprueba el contenedor y la marca del servidor de
pruebas antes de escribir.
`documents_http_smoke.py` verifica el flujo de factura con el enrutamiento y
autenticación reales de SAB. `documents_browser_smoke.cjs` lo recorre desde la
PWA compilada en AWS, incluyendo configuración fiscal y adaptación a móvil.
`restore_browser_smoke.cjs` verifica exportación cifrada, conservación de
alternativas, rechazo de propietario distinto e integridad, y recuperación en
un navegador limpio seguida de un reinicio sin conexión.
`auxiliary_http_smoke.py` y `auxiliary_browser_smoke.cjs` verifican apertura,
antecedentes y cobro parcial con diferencia de cambio y revisión independiente.
`auxiliary_offline_browser_smoke.cjs` comprueba lectura cifrada del auxiliar,
identificación inmediata de una respuesta local, recarga sin servidor y límites
documentales del paquete.
`editor_recovery_browser_smoke.cjs` comprueba recuperación tras cerrar el
navegador, separación por empresa, documentos incompletos, cuota agotada,
edición concurrente, compatibilidad de respaldos y conservación de la versión
original ante cambios de otro usuario. También retiene la captura hasta que
se confirma el guardado, bloquea cambios de empresa durante ese envío y
comprueba que el editor móvil desplace solo su tabla de líneas.
`session_lock_browser_smoke.cjs` verifica el plazo de inactividad, bloqueo
manual y entre pestañas, campos conservados ante falta de espacio, diálogos
ocultos, reapertura de la copia y una respuesta de SAB confirmada durante el
bloqueo. `users_browser_smoke.cjs` verifica creación de empresa y asignación
explícita del rol contable desde la PWA.
`conflicts_http_smoke.py` comprueba confirmaciones y cancelaciones propias,
identidades lógicas, permisos de resolución y comparación versionada en SAB.
`conflicts_browser_smoke.cjs` recorre la decisión con ambas alternativas,
respuestas perdidas, conservación de cambios posteriores y recuperación de los
envíos cifrados desde otro navegador sin repetir operaciones.
`local_selections_http_smoke.py` comprueba la recepción del historial, su
identidad inmutable y la reversión transaccional de una elección alterada.
`local_selections_browser_smoke.cjs` verifica elección sin servidor, consulta de
antecedentes, restauración, reutilización, solicitudes inciertas, dos pestañas,
agotamiento de espacio y migración de IndexedDB desde la versión anterior.
Las suites que consumen las identidades ficticias serializan su acceso mediante
el archivo de bloqueo del directorio privado.
`closings_http_smoke.py` comprueba permisos, MFA, revisión, idempotencia,
concurrencia y reapertura de meses posteriores. `closings_browser_smoke.cjs`
recorre los controles y la recuperación de una respuesta perdida desde el
compilado de AWS. Verifica la carga del papel de trabajo de caja y bancos,
el cierre bloqueado hasta adjuntarlo y la descarga del original desde el
historial. También contrasta el informe conservado con una versión posterior
y verifica las restricciones sin conexión y el diseño móvil.
`annual_http_smoke.py` comprueba preparación, aprobación separada,
contabilización y reapertura anual, recibos, permisos retirados y ámbito de
empresa. `annual_browser_smoke.cjs` usa dos usuarios y verifica que la base
de cierre anual incluya la huella del papel de trabajo de diciembre. También
cubre la confirmación incierta, los saldos del siguiente ejercicio, las
revisiones descargables, la reapertura y el uso móvil. La fixture anual
requiere los guardas del clon privado.

El worktree contable usa la rama `codex/contabilidad-sab-develop`, con
`develop` en el commit base `ede64ebcb02bd393be928f1895443a67a7e11527`.
`develop` permanece libre. Las bases reales se copian para
probar en esta PC y no se transfieren a AWS. El directorio privado, los volcados,
las credenciales y los compilados están excluidos de Git.

Las importaciones RF14 usan `POST /api/accounting/v1/companies/{company}/imports/preview`
con un archivo multipart real y `kind=third-parties|entries|opening|documents`.
Las rutas de plantillas, historial, filas, revisión XLSX, revalidación y confirmación
pertenecen al mismo módulo y a la conexión tenant de SAB. No hay otra API.
La confirmación exige `If-Match`, `preview_hash`, selección de unidades completas
e `Idempotency-Key`; su recibo se consulta como `operations/import.apply/{key}`.
La revalidación usa `import.revalidate`. Estas acciones requieren servidor y no
se incorporan a la cola sin conexión.

Cada fila identifica el RIF de la empresa y una `referencia_importacion` estable.
La huella de archivo y sus opciones recuperan una validación existente. La
referencia y el contenido de cada unidad aceptada se conservan por empresa;
reintentar o corregir otro comprobante no duplica ni sobrescribe el original.
La vista previa ensaya los mismos servicios dentro de puntos de restauración y
revierte sus registros y auditoría financiera. Al confirmar se revalidan permisos
y catálogos bajo bloqueo del libro: un error funcional rechaza la unidad completa;
un fallo de infraestructura revierte el lote seleccionado entero. Los registros
contables y documentos se crean como borradores, sin aprobación ni contabilización.
Las notas requieren una factura original ya registrada: primero se importa la
factura y luego se revalida la nota. No se sustituye una apertura existente.

El lector admite XLSX o CSV UTF-8 de hasta 2 MiB, 2.000 filas y 200 unidades.
Lee los decimales numéricos desde OOXML mediante XMLReader/ZipArchive y
Brick Math, sin el lector de PhpSpreadsheet ni conversiones a float. Bloquea
fórmulas, DTD, entidades, macros, objetos y relaciones externas; no extrae ZIP ni
acepta rutas o URLs del cliente. Las fechas numéricas respetan el sistema 1900 o
1904 y rechazan el día ficticio 60 de 1900. Los identificadores se exigen como
texto. Las plantillas y las revisiones utilizan el escritor instalado de
PhpSpreadsheet con celdas de texto explícitas y sin evaluación de fórmulas.
Referencias técnicas: [sistemas de fechas de Excel](https://support.microsoft.com/en-us/excel/date-systems-in-excel)
y [texto explícito en PhpSpreadsheet](https://phpspreadsheet.readthedocs.io/en/1.30.5/topics/recipes/).
La copia normalizada con su huella queda en el almacenamiento privado tenant;
no se publica su ruta ni se sirve mediante enlaces públicos.

`ImportFileReaderTest.php` cubre precisión original, fechas, texto identificador,
CSV, contenido externo y fórmulas. Los casos de importación de la suite del
módulo verifican atomicidad, auxiliares, datos cambiados, recibos, permisos,
cuatro plantillas y revisión reimportable. `imports_http_smoke.py` usa multipart
real y roles retirados; `imports_browser_smoke.cjs` recorre el compilado de AWS,
confirmación incierta, corrección, historial, aislamiento, descargas y móvil.

Los informes RF22 y sus descargas pertenecen al mismo módulo. La consulta
`GET reports/{kind}` admite Diario, Mayor, balance de comprobación, auxiliar
por cuenta/tercero, partidas al corte, controles de documentos e incidencias,
situación financiera y resultados preliminares. El Mayor exige una cuenta;
el auxiliar exige cuenta o tercero. Las búsquedas `report-lookups` usan el
permiso de informes, delimitan la empresa y permiten consultar catálogos
históricos inactivos. Los filtros admitidos afectan a filas y controles; los
incompatibles se rechazan. Cada página utiliza las mismas consultas que la
exportación completa, sin limitar el archivo a sus primeras 100 o 500 filas.

Las partidas se reconstruyen desde su origen y aplicaciones con sus reversos
según la fecha contable del corte; no se sustituyen por el saldo restante de
hoy. Incluyen deudas anteriores al intervalo. Los saldos iniciales del auxiliar
incluyen los grupos sin movimientos actuales. Los estados preliminares permiten
un intervalo comparativo, identifican clasificación y presentación y distinguen
resultados del período de saldos acumulados. Los libros incluyen solo lo
contabilizado. El control de documentos identifica las versiones del origen
que tienen asiento; incluir documentos pendientes es una elección explícita y
rotulada. Este control no constituye un libro fiscal. El resumen de incidencias
exporta campos seleccionados, sin su payload privado.

`POST report-exports` requiere tipo, filtros, el `review_token` de la consulta
e `Idempotency-Key`. Bajo bloqueo del libro se revisan nuevamente acceso y
versión, y se conserva la lectura completa en JSONL privado con SHA-256,
controles, número de filas, clasificación, versiones de períodos y creador.
La lectura es repetible, incluso en reintentos por interbloqueo, sin cambiar el
aislamiento predeterminado de la sesión de SAB. Una transacción ajena al módulo
debe iniciar la lectura consistente antes de consultar informes.
La captura no contabiliza ni genera efectos financieros. `report.capture`
permite recuperar su recibo; requiere servidor y no entra en la cola offline.

`GET report-exports`, `/{id}` y `/{id}/rows` consultan el historial congelado.
`/{id}/download/pdf|xlsx|csv` genera desde esos datos, conserva cada archivo y
su huella y audita la descarga. Los registros listos y sus artefactos son
inmutables en PostgreSQL. Un archivo ausente o alterado se rechaza; no se reemplaza
silenciosamente. Cada descarga exige acceso vigente, usa cabeceras privadas y
carece de URL pública. El frontend verifica tamaño, tipo y SHA-256 antes de
guardarlo. Editar el libro, catálogos o empresa después no reemplaza una copia
ya conservada. Los eventos de consulta/descarga no invalidan la revisión
financiera de cierres.

## Soportes privados y auditoría (RF24, entrega incremental)

Todo este flujo pertenece a `Modules\Accounting` y usa el usuario y la conexión
tenant de SAB. No requiere una API contable independiente.

- `GET evidence/journal_entry|source_document/{id}` consulta el caso, sus
  archivos, versiones anteriores, registros relacionados y manifiesto de la
  revisión. `POST .../attachments` requiere permiso `attachments`, multipart
  `file`, descripción `title`, motivo `reason`, `If-Match` e `Idempotency-Key`.
  `supersedes_id` añade una versión y conserva íntegra la anterior.
- `GET attachments/{id}/download|preview` exige acceso vigente a la empresa.
  El original se descarga como adjunto; la vista solo admite una imagen PNG
  recodificada. Se verifica SHA-256 en servidor y cliente y no hay URL pública.
- V1 acepta PDF, PNG/JPG, XLSX, CSV, TXT y XML de hasta 5 MiB. El tipo real,
  estructura y límites se comprueban; XML no resuelve entidades y XLSX rechaza
  macros, objetos incrustados y vínculos de datos externos. No se ejecutan
  fórmulas del soporte ni se presenta un PDF o XML arbitrario dentro del editor.
- `ACCOUNTING_ATTACHMENT_SCANNER` configura un ClamD privado por INSTREAM.
  El analizador debe confirmar el archivo y tener firmas de hasta 168 horas.
  Sin análisis, con firmas vencidas o ante una respuesta incierta se rechaza
  la carga; no se simula una verificación satisfactoria. El proceso de prueba
  `Tests/prepare_attachment_scanner.py` solo configura la red aislada del clon.
  [Operación oficial de ClamAV](https://docs.clamav.net/manual/Usage/Scanning.html).
- Los originales se guardan fuera de la web y la base, con nombres generados,
  permisos privados y ruta relativa bajo un identificador del tenant físico,
  organización y empresa. Los metadatos y versiones tienen protección de
  UPDATE/DELETE. No existe un borrado automático de evidencia confirmada.
- Un soporte nuevo retira la aprobación de borradores dependientes y la
  validación documental pendiente. No inventa una nueva revisión del origen ni
  cambia importes. La aprobación conserva un manifiesto; la contabilización
  comprueba nuevamente los archivos y sus huellas. Un asiento definitivo
  conserva todos sus campos al recibir anexos posteriores.
- `attachment.add` dispone de consulta/cancelación de recibos en `operations`.
  Es una acción con servidor; nunca entra en la cola de operaciones offline.
  La PWA puede conservar cifrados únicamente los metadatos del formulario y
  su identidad de envío. No guarda bytes de archivos en IndexedDB ni en el
  service worker. El respaldo cifrado de capturas pasa a formato 5 y mantiene
  lectura de formatos 1–4; no cambia el esquema de IndexedDB.
- `GET audit`, `audit/options`, `audit/{id}` y `audit/integrity` requieren
  permiso `audit`. La paginación conserva la secuencia máxima consultada.
  El detalle devuelve JSON como texto escapado, omitiendo credenciales y rutas
  privadas; las cifras decimales textuales conservan todos sus dígitos.
- Los eventos nuevos usan huella v2 con codificación tipada y orden canónico,
  estable tras el almacenamiento JSON de PostgreSQL, e identidad del actor al
  producirse el evento. El verificador revisa contenido, secuencia, enlaces y
  cabecera. Los eventos v1 permanecen intactos y se identifican como históricos
  de verificación limitada; no se reescriben ni se certifican falsamente.

Continúan pendientes la conciliación integral de antecedentes y anexos fiscales,
la activación de la programación del respaldo en cada instalación,
la medición de recuperación en producción y los demás alcances de
`implementation.json`.

Los informes, formatos de descarga e importaciones nuevos guardan referencias
relativas bajo el almacenamiento privado del tenant, la organización y la
empresa. Tras restaurar la base y los archivos, el servicio reconstruye la
ruta con la conexión activa y verifica la huella conservada. Los expedientes
anteriores con ruta absoluta siguen disponibles en una instalación sin
configuración de recuperación si coinciden su ubicación registrada, su ámbito
y su huella. El lector rechaza enlaces simbólicos en las rutas privadas.

Para reubicar un archivo histórico, configura `ACCOUNTING_ARCHIVE_RECOVERY_DESTINATION`
con el UUID de la instalación que recibe el respaldo y
`ACCOUNTING_ARCHIVE_RECOVERY_PUBLIC_KEY` con la clave pública Ed25519 de la
autoridad de respaldo en hex minúsculo. La autoridad conserva su clave privada
fuera del servidor web y verifica el inventario y la pertenencia original de
cada archivo antes de firmar. No se deduce su procedencia por coincidencia de
UUID o huella. Usa un UUID distinto para cada instalación aunque compartan
nombres de base de datos. Conserva la configuración del destino al mover su
raíz privada. Un destino configurado para recuperación exige el comprobante
firmado al consultar cualquier archivo histórico con ruta absoluta.

`accounting:restore-archive` acepta el archivo de respaldo y un comprobante
individual. El JSON exterior contiene `payload`, una cadena con el texto JSON
original, y `signature`, la firma Ed25519 de ese texto precedido por
`accounting.private-archive-recovery.v1` y un byte NUL. La firma se representa
en hex minúsculo. El contenido firmado incluye `format` con el mismo valor,
`backup_id`, `source_deployment`, `destination_deployment`, `tenant_schema`,
`organization_id`, `company_id`, `kind` (`report`, `report-artifact` o `import`),
`record_id`, `reference` (referencia relativa canónica), `legacy_path_sha256`,
`file_sha256` y `bytes` (entero). La huella de la ruta se obtiene del valor
absoluto tal como lo conserva el registro histórico. El comando comprueba la
conexión del tenant, el ámbito de la empresa y ambas huellas antes de publicar.

```sh
php artisan accounting:restore-archive \
  --hostname=empresa.ejemplo.local \
  --company=00000000-0000-4000-8000-000000000001 \
  --receipt=/respaldo/informe.recibo.json \
  --file=/respaldo/informe.bin
```

El archivo recuperado y el comprobante firmado se conservan bajo la ruta
privada del tenant. El registro y las huellas históricos siguen intactos. El
comando admite reintentos con los mismos bytes y exige revisión si la ubicación
contiene otra evidencia. Se recupera cada formato de descarga con su propio
comprobante y se conserva la firma para validar su lectura tras otro traslado.

En PostgreSQL, el respaldo de SAB guarda la carpeta privada actual del tenant
bajo `files/<base>/accounting/`. Los archivos históricos con registro y huella
verificados quedan en `files/<base>/accounting-legacy/<organización>/<empresa>/`,
seguidos de la referencia canónica. `sab:restore-tenant` extrae estos archivos
en el directorio privado de restauración. Para publicar un archivo histórico
en la carpeta contable activa, proporciona el archivo extraído y su comprobante
firmado a `accounting:restore-archive`. La activación de la base conserva los
archivos históricos extraídos y sus referencias en la base.

Para `bk:bd todos --quiesced`, los originales y vistas previas registrados
deben existir y coincidir con sus huellas antes de publicar el ZIP. SAB
verifica también el ZIP parcial antes de reemplazar o publicar el respaldo.
Mantén la ventana de mantenimiento y detén los procesos que puedan escribir
durante el corte. La comprobación de sesiones activas complementa el control
de escritores. Bloquea también las escrituras de integraciones externas antes
de iniciar el comando y hasta copiar la configuración y la semilla de firma.

### Copia cifrada de PostgreSQL en un segundo destino

Prepara una carpeta temporal local de modo `0700`. Ejecuta
`php artisan bk:bd todos --quiesced` y coloca el ZIP verificado en
`database/sab.zip` dentro de esa carpeta. En la misma ventana guarda copias
privadas del entorno efectivo de SAB en `configuration/sab.env` y de la
semilla configurada en `recovery/workspace-ed25519.seed`. Crea `capture.json`
con `format` igual a `accounting.sab-postgresql-snapshot.v1`,
`installation_id` igual al UUID de esta instalación y `captured_at` en UTC
con sufijo `Z`.

Con el destino independiente ya montado y un llavero que tenga la llave
privada de firma y la pública de recuperación, ejecuta desde SAB:

```sh
python3 modules/Accounting/Operations/server_backup.py create --postgres \
  --source "$SAB_CAPTURE_DIR" --output "$SAB_EXTERNAL_ARCHIVE" \
  --keyring "$SAB_PUBLISH_KEYRING" --signer "$SAB_BACKUP_SIGNER" \
  --recipient "$SAB_BACKUP_RECIPIENT" --installation "$SAB_INSTALLATION_UUID"
```

Ensaya desde un entorno aislado con acceso al archivo publicado y al llavero
de recuperación. Ese llavero contiene la llave privada de descifrado y la
pública de firma. Usa una ruta de salida nueva:

```sh
python3 modules/Accounting/Operations/server_backup.py restore \
  --input "$SAB_EXTERNAL_ARCHIVE" --output "$SAB_RESTORE_DIR" \
  --keyring "$SAB_RESTORE_KEYRING" --signer "$SAB_BACKUP_SIGNER" \
  --installation "$SAB_INSTALLATION_UUID"
```

La salida incluye `snapshot/database/sab.zip`. Úsalo con
`sab:restore-central` y `sab:restore-tenant` en bases vacías e independientes.
Conserva la clave de aplicación y la semilla recuperadas. Ajusta las
conexiones y destinos del entorno recuperado para mantenerlo aislado antes
de iniciar SAB. Los comandos de restauración validan la estructura y las
huellas internas del ZIP. Revisa los totales y soportes antes de reactivar
la instancia.

En el ensayo local se restauraron el esquema de SAB y la base del tenant con
sus triggers, además de los archivos de una empresa ficticia en una raíz
privada diferente. Coincidieron los totales, las partidas abiertas, el corte,
la auditoría y las huellas de informe, importación y adjunto. Se conserva la
evidencia de ese alcance en `implementation.json`.

En PostgreSQL, la captura nativa vincula su época al identificador del clúster,
al OID de la base y a la línea temporal WAL activa. Una promoción que cambie
de línea temporal requiere revisar la época antes de reanudar las escrituras
capturadas y la publicación. Las copias físicas independientes pueden
conservar o repetir esos identificadores, por lo que el procedimiento de
recuperación también debe contrastar la evidencia con el registro externo
del respaldo y de la instancia autorizada.

Desde **Auditoría y archivo**, un administrador con permiso `backup` y
verificación reciente puede generar y descargar el expediente de la empresa
activa. La API `POST companies/{company}/company-exit` lee una vista consistente
del libro y transmite un ZIP con archivos JSONL, soportes e informes verificados
y `manifest.json`. El manifiesto identifica la empresa, los conteos, el control
del Diario contabilizado, el estado de la auditoría y la huella SHA-256 de cada
componente. La PWA comprueba empresa, longitud y huella del ZIP antes de guardarlo.

La proyección conserva los documentos y revisiones, asientos, catálogos y
el historial contable seleccionado. Los detalles internos omitidos quedan
descritos en el manifiesto. Los hashes de origen corresponden a la evidencia
original. Las huellas del ZIP corresponden a los datos que contiene. El límite
es 100 MiB y un soporte requerido ausente impide finalizar la descarga. El
expediente se descarga con conexión y requiere una nueva confirmación del
administrador tras renovar su verificación en dos pasos.

### Respaldo operativo cifrado

`Operations/server_backup.py` se ejecuta desde el host de operaciones con
Python 3.9 o posterior, GnuPG con `--assert-signer` y Linux con `renameat2`.
La captura directa usa el cliente de MySQL 5.7 en el contenedor de SAB.
El operador custodia las claves privadas fuera de las copias publicadas y
selecciona las huellas completas de la autoridad firmante y del custodio de
recuperación. Los llaveros y el área temporal local deben ser privados. El
destino final corresponde a un volumen independiente del servidor.

La acción `capture` comprueba que los contenedores declarados con `--writer`
estén detenidos antes y después de copiar los archivos. El operador incluye
todos los procesos de aplicación, colas y programadores y pausa cualquier
escritor que se ejecute fuera de ellos. Durante la captura, una conexión de
MySQL mantiene el bloqueo global de lectura. El primer `--schema` identifica
el registro central y los restantes deben coincidir con `websites.uuid` en
esta instalación Hyn. El SQL incluye triggers, rutinas y eventos.
`--with-binlog` conserva la coordenada efectiva de ese bloqueo. La copia
incluye los directorios de los tenants, las cargas públicas y el almacenamiento
privado contable, el entorno efectivo de SAB y la semilla de 32 bytes usada
para las autorizaciones locales. Conserva el checkpoint nativo vigente en
su destino externo y compáralo al reanudar la publicación.

```sh
python3 modules/Accounting/Operations/server_backup.py capture \
  --mysql sab-mysql --mysql-options /run/secrets/sab-backup.cnf \
  --schema tenancy --schema tenancy_bbc --writer sab-php --with-binlog \
  --configuration /ruta/privada/sab.env --workspace-seed /ruta/privada/workspace-ed25519.seed \
  --tenant-files /ruta/privada/tenants --private-files /ruta/sab/storage/app/accounting/private \
  --public-uploads /ruta/sab/public/uploads --staging /ruta/privada/captura \
  --keyring /ruta/privada/llavero --signer "$FIRMANTE" --recipient "$CUSTODIO" \
  --installation "$INSTALACION" --output /respaldo-independiente/sab-fecha.gpg \
  --anchor /respaldo-independiente/sab-fecha.anchor.json
```

`create` permite cifrar y firmar una captura estable ya preparada. Conserva
`capture.json`, `database/sab.sql`, `configuration/sab.env`,
`recovery/workspace-ed25519.seed`, `storage/tenants`, `storage/accounting/private`
y `storage/uploads`. `capture.json` usa `accounting.sab-server-snapshot.v1`,
`installation_id`, `captured_at` en UTC, `schemas` y, si existe, `binlog` con
`file`, `position`, UUID de MySQL y huella de la posición para bases que inician
una cadena. `restore` autentica todo el paquete con la huella del
origen y el UUID de instalación, coteja cada archivo y publica el resultado
verificado como `snapshot/` bajo un directorio nuevo. Reserva espacio para
el TAR temporal y el árbol extraído. Aplica el SQL y los binlogs desde ese
resultado en una base descartable y conserva el manifiesto para el ensayo.

```sh
python3 modules/Accounting/Operations/server_backup.py restore \
  --input /respaldo-independiente/sab-fecha.gpg --output /ensayos/sab-recuperado \
  --keyring /ruta/privada/llavero-recuperacion --signer "$FIRMANTE" \
  --installation "$INSTALACION"
```

### Archivo incremental de binlogs

Para una cadena nueva, conserva el ancla firmada de `capture --with-binlog
--anchor` junto a la copia base y usa un directorio nuevo de segmentos para
esa base. `binlog_archive.py archive` toma el inventario del mismo MySQL,
comprueba el UUID y la posición esperada y conserva únicamente segmentos
cerrados. Verifica el checksum CRC32 y el enlace a la siguiente rotación.
Publica cada segmento cifrado con un recibo firmado que enlaza la huella del
recibo anterior. La primera ejecución inicializa expresamente el control
externo de la cadena. Las siguientes consultan ese control, reanudan una
publicación interrumpida y rechazan la pérdida de un segmento confirmado.

```sh
python3 modules/Accounting/Operations/binlog_archive.py archive \
  --mysql sab-mysql --mysql-options /run/secrets/sab-backup.cnf --rotate \
  --anchor /respaldo-independiente/sab-fecha.anchor.json \
  --chain /respaldo-independiente/segmentos-fecha \
  --checkpoint /control-externo/segmentos-fecha.json --initialize-checkpoint \
  --staging /ruta/privada/captura --installation "$INSTALACION" \
  --keyring /ruta/privada/llavero --signer "$FIRMANTE" --recipient "$CUSTODIO"
```

En el programador, ejecuta `archive` con la misma configuración y omite
`--initialize-checkpoint`. Ajusta la frecuencia de rotación y el margen de
transferencia según los tiempos medidos en la instalación. Conserva el
control externo fuera de la cadena y del almacenamiento que se restaura.
Antes de purgar segmentos de MySQL, comprueba que haya una copia base y
una cadena válida que cubran el intervalo de recuperación requerido. Ante
una reinstalación o un reinicio de la numeración, prepara una base y una
cadena nuevas. Mantén la anterior según su política de retención.

`prepare` coteja la huella del manifiesto completo con el ancla firmada y
verifica el SQL recuperado. Usa `--through` y `--receipt-sha256` del
punto externo elegido. Valida y descifra todos los segmentos hasta ese
archivo antes de publicar el directorio de resultado. `plan.json` da el
orden de archivos y la posición inicial que aplica al primero. Reproduce
los segmentos en la instancia desechable con `mysqlbinlog` y coteja los
controles antes de reanudar el servicio.

### Archivos posteriores al respaldo base

Al crear la base con `--with-binlog --anchor`, puedes guardar una copia
privada del inventario con `--manifest-copy=/control-privado/base.json`.
También puedes usar el `manifest.json` de una base recuperada y verificada.
El inventario contiene nombres y huellas de archivos. Guárdalo en un
directorio privado. La captura de archivos coteja el inventario con el
ancla firmada y necesita las huellas de la base.

Confirma que la publicación de la base terminó antes de usar su ancla.
Si una interrupción dejó la base cifrada y el ancla pero falta la copia
del inventario, recupérala desde el respaldo verificado. Si falta el
ancla, usa nombres nuevos para tomar otra base coordinada y conserva el
respaldo anterior según la retención.

Detén los procesos que puedan escribir en SAB o en sus volúmenes. Declara
todos los contenedores de aplicación, colas y programadores con
`--writer`. Durante el bloqueo de lectura de MySQL, la captura lee y
comprueba los tres árboles de almacenamiento. Incluye originales, vistas
previas, informes, importaciones y recibos históricos en sus rutas
existentes. Conserva el inventario completo y cifra solo los archivos
nuevos o modificados desde la base. Si cambió la configuración, la
semilla de firma o la lista de tenants, prepara una base nueva.

```sh
python3 modules/Accounting/Operations/storage_archive.py capture \
  --mysql sab-mysql --mysql-options /run/secrets/sab-backup.cnf \
  --schema tenancy --schema tenancy_bbc --writer sab-php \
  --configuration /ruta/privada/sab.env --workspace-seed /ruta/privada/workspace-ed25519.seed \
  --tenant-files /ruta/privada/tenants --private-files /ruta/sab/storage/app/accounting/private \
  --public-uploads /ruta/sab/public/uploads --staging /ruta/privada/captura \
  --keyring /ruta/privada/llavero --signer "$FIRMANTE" --recipient "$CUSTODIO" \
  --installation "$INSTALACION" --anchor /respaldo-independiente/sab-fecha.anchor.json \
  --base-manifest /control-privado/base.json --output /respaldo-independiente/archivos-fecha-hora
```

Registra la coordenada devuelta y la huella `receipt_sha256` del corte
fuera de los respaldos que se van a restaurar. El corte queda disponible
para recuperación cuando la cadena archivada contiene el segmento que
nombra `binlog.file`. Conserva el recibo de ese segmento, incluso si la
cadena ya tiene segmentos más recientes. Elige las huellas del corte y
del segmento en el registro independiente.

```sh
python3 modules/Accounting/Operations/storage_archive.py prepare \
  --keyring /ruta/privada/llavero-recuperacion --signer "$FIRMANTE" \
  --installation "$INSTALACION" --anchor /respaldo-independiente/sab-fecha.anchor.json \
  --chain /respaldo-independiente/segmentos-fecha \
  --base-manifest /ensayos/sab-recuperado/snapshot/manifest.json \
  --cut /respaldo-independiente/archivos-fecha-hora --cut-receipt-sha256 "$HUELLA_CORTE" \
  --receipt-sha256 "$HUELLA_SEGMENTO" --output /ensayos/sab-corte-hora
```

El resultado contiene `storage/` completo y los binlogs necesarios en
`binlogs/`. Restaura el SQL, la configuración y la semilla verificados de
la base. Reproduce los segmentos en el orden de `binlogs/plan.json` y usa
`start_position` como `--start-position` solo en el primero. El último
archivo termina exactamente en `stop_position`, incluso si el segmento
archivado contiene transacciones posteriores. Usa el árbol de archivos
obtenido como reemplazo completo en el destino aislado para respetar las
eliminaciones desde la base. Coteja el libro recuperado antes de reactivar
SAB y conserva el checkpoint nativo en su almacenamiento independiente.

### Ciclo programado de respaldo

`backup_cycle.py` coordina el corte de almacenamiento y el archivado de
MySQL en una ventana de mantenimiento. Programa `run` después de detener
los escritores definidos en la instalación. Puedes invocar `status`
desde el monitoreo sin acceso al servidor MySQL. Usa un único programador
de cortes por cadena, incluida la rotación del segmento que contiene cada
corte. Los segmentos que el ciclo publica firman el prefijo y la posición
exacta que quedaron verificados antes de cifrarlos.

Guarda un perfil JSON con permisos `0600`. El perfil selecciona la misma
base, esquema y árboles que la captura manual. El ancla debe incluir la
huella firmada de la base cifrada. Toma una base nueva si el ancla anterior
solo conserva la huella del manifiesto. Prepara el directorio de
cortes vacío. Mantén `state` y `checkpoint` en almacenamiento privado
independiente de los archivos de respaldo.

```json
{
  "installation": "416c4d0b-fb5a-48db-b481-c02b8754808e",
  "anchor": "/respaldo-independiente/sab-fecha.anchor.json",
  "base_archive": "/respaldo-independiente/sab-fecha.gpg",
  "base_manifest": "/control-privado/base.json",
  "chain": "/respaldo-independiente/segmentos-fecha",
  "cuts": "/respaldo-independiente/cortes-fecha",
  "checkpoint": "/control-privado/segmentos.json",
  "state": "/control-privado/ciclo.json",
  "mysql": "sab-mysql",
  "mysql_options": "/run/secrets/sab-backup.cnf",
  "schema": ["tenancy", "tenancy_bbc"],
  "writer": ["sab-php"],
  "configuration": "/ruta/privada/sab.env",
  "workspace_seed": "/ruta/privada/workspace-ed25519.seed",
  "tenant_files": "/ruta/privada/tenants",
  "private_files": "/ruta/sab/storage/app/accounting/private",
  "public_uploads": "/ruta/sab/public/uploads",
  "staging": "/ruta/privada/captura",
  "keyring": "/ruta/privada/llavero",
  "signer": "HUELLA_COMPLETA_DEL_FIRMANTE",
  "recipient": "HUELLA_COMPLETA_DEL_CUSTODIO",
  "max_age_seconds": 900,
  "max_mib": 102400
}
```

```sh
# Una vez, al iniciar el registro operativo de la cadena.
python3 modules/Accounting/Operations/backup_cycle.py initialize --config /control-privado/perfil.json
# En la ventana programada, con los escritores detenidos para la captura.
python3 modules/Accounting/Operations/backup_cycle.py run --config /control-privado/perfil.json
# Desde el monitoreo, comprueba evidencia y antigüedad del último corte.
python3 modules/Accounting/Operations/backup_cycle.py status --config /control-privado/perfil.json
```

El ciclo registra la intención antes de la captura. Si falla el archivado,
el siguiente `run` conserva el corte firmado y termina de confirmar su
segmento. Una captura ya publicada puede reanudarse con los escritores
activos. Si otro proceso archivó el segmento primero, el ciclo coteja
los bytes del binlog original y firma la prueba del corte. Conserva el
segmento de origen hasta que finalice esa comprobación.
La confirmación conserva `cut_receipt_sha256` y
`segment_receipt_sha256`, que sirven para `storage_archive.py prepare`.
Si falta el registro independiente, recupera ese registro antes de
continuar. El comando `initialize` exige un directorio de cortes nuevo.

`status` comprueba la base cifrada, las firmas y los archivos necesarios para
recuperar el último corte confirmado. Devuelve `pending`,
`never_confirmed` u `overdue` con salida distinta de cero. Una operación
simultánea o una pérdida de evidencia también devuelve un error. Configura
la alerta con `max_age_seconds` y mide la pausa de los escritores y los
tiempos de recuperación con el volumen de cada instalación.

### Verificación antes de reactivar SAB

Con los escritores detenidos en el origen, conserva la huella
`controls_sha256` de cada tenant en el registro independiente del corte. Si
usas recuperación incremental, asocia la huella a la coordenada SQL elegida
y a la copia de archivos que corresponde al mismo corte. Usa el modo de
captura nativa que conste en ese registro. El ejemplo corresponde a un
tenant cuya captura aún estaba inactiva.

```sh
php artisan accounting:verify-recovery --hostname=contabilidad.ejemplo.com \
  --native-mode=inactive --record-controls
```

Tras aplicar la copia y los segmentos SQL correspondientes en el destino
aislado, mantén detenidos la aplicación, las colas y los programadores.
En la recuperación física de PostgreSQL esos segmentos son los archivos WAL.
Repite la comprobación con la huella guardada en el origen.

```sh
php artisan accounting:verify-recovery --hostname=contabilidad.ejemplo.com \
  --native-mode=inactive --expected-controls-sha256="$HUELLA_DEL_CORTE"
```

El comando coteja el Diario y la cadena de auditoría de cada empresa,
incluidas las inactivas. Lee los originales, vistas previas, informes,
descargas e importaciones conservadas con sus huellas. La huella de
controles incluye las definiciones de triggers contables, los controles
de saldos, las cabeceras de auditoría y las referencias a archivos.
`checks_passed` corresponde al registro de controles en el origen.
`ready` confirma ese conjunto de controles frente a la huella externa.
`blocked` y `review_required` devuelven un código de salida distinto de
cero. `capture_binding_reviewable` indica que el punto de control y la
huella externa coinciden, los libros y archivos están íntegros y la
captura sigue bloqueada por la identidad de la base restaurada. El
indicador permite distinguir ese caso de un respaldo incompleto o
dañado. En ese caso, `capture_binding_review` incluye la identidad
conservada, la identidad restaurada, el corte y la huella de los
controles. Su huella identifica esa revisión y ese destino concretos.
Con `--capture-authorization=<archivo>`, el comando coteja una
autorización con la revisión calculada. Configura la clave pública Ed25519
en hexadecimal en `ACCOUNTING_CAPTURE_RECOVERY_PUBLIC_KEY`. El archivo
contiene `payload` como texto JSON y `signature` como firma hexadecimal.
El texto firmado es `accounting.capture-recovery-authorization.v1`,
un byte nulo y el `payload` exacto. El payload incluye ese mismo
`format`, la `review_sha256`, la `source_fence_sha256` del acta que
acredita el cese de escritura en el origen, y `expires_at` como segundo UTC.
La verificación de esta firma se informa por separado. La captura
permanece bloqueada hasta aplicar el cambio de identidad.

Para recuperar una época con publicación programada, conserva el diario
externo original y confirma el cese de escritura en el origen. En el
destino aislado, mantén detenidos la aplicación, los procesos que
escriben archivos y el programador. Con `--record-binding-intent`,
el comando guarda la intención en el diario externo. Repite el comando
con `--apply-binding-intent` para efectuar el cambio en PostgreSQL.
Esta operación requiere modo de mantenimiento y un rol con permisos para
mantener el trigger del control de captura. Al reintentar tras una
interrupción, el comando coteja el mismo recibo externo antes de
confirmar el resultado. El Diario, las huellas de eventos y las líneas
base siguen vinculados a la identidad histórica. La captura recuperada
requiere el diario externo original para publicar. Para una recuperación
posterior de la misma época, conserva el diario actualizado y firma una
autorización para el nuevo destino. Cada recibo conserva la huella del
anterior y mantiene la identidad original de la época.
Los eventos de auditoría de versión 1 requieren revisión de sus
evidencias históricas. Conserva también la verificación criptográfica
del respaldo y de los segmentos SQL para acreditar la copia íntegra.

Tras una promoción de PostgreSQL, el cotejo puede confirmar las huellas del
corte y de los archivos y devolver a la vez `NATIVE_STREAM_BINDING`. Registra
ambos resultados y conserva la revisión de la época como condición para
reanudar la publicación. Para medir el tiempo de recuperación, registra el
inicio de la interrupción y la hora de reapertura aprobada. Para medir la
pérdida de datos del ensayo, compara el último punto confirmado originalmente
con el último punto verificable en la copia recuperada.

Con publicación manual, usa `--native-mode=manual`, `--native-epoch` y el
último punto externo en `--checkpoint-sequence` y `--checkpoint-hash`. Si
la captura estaba activa sin publicaciones, indica secuencia cero y
omite la huella. Para publicación programada, usa `--native-mode=scheduled`,
la época y la semilla registradas al armar el programador. Monta por
separado el directorio vigente de `ACCOUNTING_NATIVE_CHANGE_CHECKPOINT_DIR`,
con el diario y su archivo de bloqueo existentes. La verificación lee los
puntos confirmado y pendiente, conserva sus archivos y coteja el cursor
exacto de recuperación. Un cambio de identidad del servidor o de la
conexión puede conservar un historial comprobable. En ese caso el comando
devuelve `NATIVE_STREAM_BINDING` y mantiene la publicación pendiente de
revisión operativa.

PDF utiliza el mPDF instalado en SAB; XLSX se escribe en flujo con XMLWriter
y ZipArchive, con celdas de texto explícito, sin fórmulas ni conversión de
importes a float. CSV UTF-8 usa punto decimal, separador de punto y coma y
registros de identificación, detalle y control; requiere importar referencias
e importes como texto en hojas de cálculo. Los textos con prefijos de fórmula
reciben protección por apóstrofo ([referencia OWASP](https://owasp.org/www-community/attacks/CSV_Injection)).
Se preservan todos los dígitos de importes grandes. Los tres formatos incluyen
empresa/RIF, filtros, generación, versiones y controles. No se redondean
movimientos contabilizados fuera de la precisión VES para ocultarlos: la
exportación se bloquea. El límite explícito de datos/archivo es 100 MiB, con
rechazo completo, sin truncamiento. XLSX divide hojas al alcanzar su máximo
de filas y rechaza textos que no caben en una celda; CSV conserva esos textos.

`ReportIntegrationAssertions.php` verifica reversos, históricos, comparativos,
502 líneas, aperturas sin movimiento, precisión, fórmulas literales, integridad
y los nueve tipos por tres formatos. `TenantDBIsolationTest.php` usa otra
conexión a la base temporal para comprobar una lectura repetible tras un
reintento. Las suites `reports_http_smoke.py` y `reports_browser_smoke.cjs`
comprueban las descargas HTTP reales y la PWA compilada en AWS, con datos
ficticios dentro de la copia privada. Sin conexión solo se consultan los
estados incluidos en la copia preparada; no se conservan versiones definitivas.

La implementación sigue en desarrollo. Las importaciones y estos informes no
completan por sí solos los flujos fiscales, conciliaciones de origen, adjuntos,
auditoría visible y respaldo integral. Restan las aplicaciones de anticipos,
notas y tributos en liquidaciones, la elección conjunta de formularios
todavía incompletos y casos adicionales de documentos manuales y autorización
local frente a cambios del reloj.

El historial de origen permite comparar la revisión aplicada y las revisiones
posteriores de SAB, con enlaces desde documentos y comprobantes. Las decisiones
conservan motivo, actor, versiones y evidencia anterior/posterior. Los registros
históricos v1 mantienen su alcance limitado de verificación; no se reescriben.
Si una decisión no coincide con su huella, el historial omite su motivo y acción
y señala la incoherencia. Esta huella detecta alteraciones de contenido; no es
una firma electrónica ni impide una alteración coordinada de datos y huella.

Resolver un cambio requiere permisos, MFA, versión e identidad de operación.
Los cambios monetarios requieren corregir primero sus efectos mediante reversos
aprobados y contabilizados. La nueva revisión queda pendiente de validación, sin
contabilización automática. Una revisión ya recibida no puede aplicarse otra
vez para borrar su clasificación fiscal o evidencia revisada. La ausencia del
documento nativo se registra como ausencia, sin inferir una anulación.

El frontend conserva las identidades de `source.resolve` en una base IndexedDB
separada, antes del POST. La transacción impide sustituir un envío incierto desde
otra pestaña. Este registro contiene identificadores vinculables y la acción;
no está cifrado y no contiene motivos, importes, documentos, credenciales ni
recibos. El cuerpo de un envío permanece en memoria y se elimina al bloquear o cerrar
sesión, incluso si la escritura local seguía en curso. Un motivo todavía no
enviado se mantiene protegido en la pantalla bloqueada; no se descarta como
consecuencia de una notificación o una recarga de contexto. Tras recargar, el usuario
debe entrar con su cuenta y empresa y abrir Revisión de origen: puede consultar
el recibo o cancelar expresamente, sin reconstrucción ni reenvío automático.
Un fallo de almacenamiento bloquea nuevos envíos. Los motivos todavía no
enviados no se sustituyen por notificaciones de otra pestaña.

El respaldo cifrado v6 puede conservar esta bitácora para consultarla desde
otro navegador autorizado. Los recibos confirmados de origen y los reintentos
verifican de nuevo la resolución real y su correspondencia con la solicitud,
incidencia y documento histórico antes de permitir retirar la identidad local.
Una incoherencia devuelve 409 y conserva los registros originales.

`sources_browser_smoke.cjs` comprueba la revisión de origen, MFA, historial,
respuesta perdida, cancelación, ausencia y comportamiento móvil/sin conexión.
`source_journal_browser_smoke.cjs` verifica IndexedDB real, cuota agotada,
pestañas desactualizadas, conservación del motivo, cancelación y recuperación
tras recarga. Se ejecutan únicamente en el clon privado aislado con datos
ficticios, respetando el límite de solicitudes nativo de SAB. RF13 aún requiere
conciliación de documentos, cobros, pagos y anexos fiscales con vínculos revisados;
el historial y las decisiones individuales no certifican esa conciliación integral.

La prueba aislada de contabilización simultánea envía la misma operación dos
veces, pierde una de las respuestas y comprueba el correlativo único. El recibo,
las líneas del Diario y el movimiento del Mayor corresponden al mismo asiento.

La prueba de publicación fuera de orden (CA08) usa una factura con IVA y un
cobro ya contabilizado. Una transacción con un identificador mayor se publica
primero y la anterior se publica al confirmar. Republicar conserva la huella.
Recibir dos veces la versión modificada de la factura abre una sola incidencia
y conserva íntegros el registro fiscal, el cobro, sus aplicaciones y el diario.

## Cortes de conciliación de SAB (RF13, entrega incremental)

Si SAB registra un reverso después del cierre, la aplicación documental
conserva el importe vigente al fin del corte y la fecha del reverso posterior.
La observación actual conserva el estado reversado. Un vínculo contable
sin verificación vigente conserva su reserva y queda en revisión.
Para caja y banco se exige un movimiento único de SAB con el destino,
la moneda, la fecha y los importes exactos del reverso verificados. Si esa
evidencia es insuficiente, el importe histórico queda indeterminado.
El corte que incluye la fecha del reverso muestra su importe negativo en
Reversos de caja y banco en SAB. El grupo de reversos cotejados conserva
por separado las asociaciones revisadas y la contrapartida contable.
El reverso documental publicado conserva el importe negativo en la moneda
de la factura si la aplicación permanece idéntica en ambas imágenes de SAB
y se puede acreditar la moneda de la factura. La revisión sigue abierta
hasta cotejar el importe completo con asientos reversados.

Un comprobante de retención recibido puede recuperarse de un sello fiscal
aunque SAB haya eliminado después el comprobante y la factura. El corte
exige ambas eliminaciones publicadas en ese orden y una cadena continua de
la factura atribuida al mismo emisor. Conserva el comprobante sellado y
abre una tarea de revisión.

Si un pago de compra existía antes de activar la captura, el corte puede
recuperar su imagen anterior al primer cambio o eliminación publicado.
La imagen y la acreditación deben coincidir con la línea base sellada,
sin un evento anterior del pago ni una eliminación intermedia de la compra.
El corte conserva la huella de esa línea base en la fila recuperada.
La fila recuperada aporta evidencia documental. Los totales de tesorería
requieren evidencia propia del movimiento.

Las eliminaciones de pagos de compras desde SAB conservan la fecha de Caracas
y la moneda documental junto al evento de captura, incluso al eliminar la
compra completa. Con un antecedente verificado y el evento publicado, el corte
permite cotejar el reverso con la aplicación y el asiento reversado.
La verificación de recuperación incluye la cantidad y la huella del registro
de eliminaciones. Si falta una evidencia que estaba en el control externo,
el resultado queda bloqueado aunque coincida el cursor de publicación.

En las notas de venta, el corte conserva los cobros posteriores que SAB ya
muestra como observaciones de la captura. Las tareas de cotejo de aplicaciones
se determinan con los cobros fechados hasta el fin del corte.

En caja, un cobro directo con reverso verificable conserva el ingreso por
su fecha original y registra la contrapartida negativa en la fecha del
reverso de SAB. Si el asiento inverso aún no consta en el corte, se mantiene
una tarea de revisión. Cuando SAB elimina la fila original del cobro, un
movimiento nuevo conserva la generación de la nota, el RIF emisor y los
importes exactos del cobro. El corte verifica esos datos y exige un único
movimiento con reverso acreditado. Si SAB conserva más de un movimiento
para el mismo cobro eliminado, la nota permanece en el corte con una tarea
de revisión y ese cobro queda fuera del total de caja. Para un movimiento histórico, el
asiento del cobro puede aportar el vínculo y los importes originales.
Los movimientos históricos sin un vínculo verificable con la nota quedan
pendientes de atribución.
Un corte con sello fiscal también indica si la huella del contexto coincide
con la última versión del movimiento publicada en la secuencia sellada.
La cifra de caja del corte sigue describiendo los movimientos observados
y la coincidencia publicada se conserva por separado.


Los vínculos revisados de aplicaciones y caja conservan su reserva. Si la
fecha de SAB o la fecha contable cae después del fin del corte, ese vínculo
se conserva como evidencia posterior y no integra el importe cotejado.

El historial de pagos de compras incluye también los reversos de tesorería
verificados cuya fecha cae dentro del corte, aunque el pago original sea
anterior. Conserva ambas fechas y exige la misma acreditación de empresa y
la continuidad del movimiento. El grupo **Reversos de caja cotejados**
suma los vínculos acreditados en negativo por moneda. Usa la fecha del
reverso en cada lado del cotejo. Los totales de movimientos de caja se
presentan por separado. La observación por sí sola no acredita un
efecto en el libro mayor. El vínculo de caja revisado puede incorporar
el cotejo del reverso cuando coinciden la acreditación, el destino, la moneda
y el importe del movimiento original, y el asiento inverso fue contabilizado
dentro del corte. El historial del pago y el vínculo de caja muestran el
mismo cotejo y permiten abrir el asiento inverso. La verificación del corte
comprueba que ambas referencias coincidan. Esta evidencia no vuelve a sumar
el pago en los totales ni libera reservas del vínculo.
Para una aplicación al proveedor revisada, la misma evidencia de origen puede
acreditar el reverso de la aplicación. El corte exige la acreditación
conservada, la moneda y el importe del pago original, así como la partida
inversa comprobada en el auxiliar. El grupo **Reversos de aplicaciones
cotejados** presenta cada importe vinculado en negativo, por moneda y por
la fecha del reverso de cada lado. Una aplicación parcial aporta solo el
importe atribuido. El grupo se consulta separado del efectivo.
El manifiesto resume los vínculos de reverso cotejados por origen y por
finalidad. Cada vínculo se cuenta una sola vez aunque aparezca en ambos
lados del corte. La consulta verifica el resumen contra las páginas selladas.

La línea base técnica de pagos de compras se captura con
`accounting:native-changes baseline-purchase-payments --hostname=<tenant> --epoch=<uuid>`
y se verifica con `verify-baseline-purchase-payments` y los mismos parámetros.
Los comandos devuelven el manifiesto y su huella. Las imágenes quedan privadas
en el tenant y conservan la revisión de acreditación observada cuando existe.
Ese vínculo refleja el momento de la observación. El comando
`replay-purchase-payments` verifica las revisiones publicadas posteriores y
resume estados con una huella. Una cadena discontinua queda sin verificar.
El comando no expone imágenes privadas ni asigna movimientos al libro.
El corte conserva las observaciones de la línea base cuya fecha de pago está
en el intervalo y cuya decisión de acreditación corresponde a la empresa y
origen consultados. Son antecedentes sellados separados de las revisiones
publicadas y de los importes contables. La reconstrucción de sus efectos en
el libro mayor sigue pendiente.

`GET/POST companies/{company}/sab/reconciliations` permite consultar el historial
y conservar un corte bajo demanda. `GET .../reconciliations/{id}?page=N` comprueba
el manifiesto, todas sus páginas y la correspondencia de sus tareas antes de
devolver una página. Capturar exige integración, auditoría, sesión verificada,
`Idempotency-Key`, `from`, `to` y el `source_company_id` revisado. Cambiar el vínculo
del libro no cambia el origen de una solicitud pendiente. Consultar o reintentar
un recibo confirmado vuelve a comprobar la evidencia real que conservó.

La captura inicia su propia transacción de lectura repetible y bloquea el libro
antes de establecer la vista consistente. Rechaza transacciones anidadas; su
secuencia por empresa ordena capturas que comparten el mismo segundo. Conserva
empresa/RIF, actor, fechas, procedencia, cobertura, agrupaciones exactas,
documentos, movimientos, diferencias, páginas y huellas canónicas. MySQL impide
modificar o borrar manifiestos y páginas, y conserva la identidad y evidencia
originales de las tareas. No recibe documentos ni crea o modifica asientos.

El conjunto incluye ventas y compras por fecha documental, aplicaciones por fecha
de pago y documentos con efectos contabilizados dentro del intervalo, aunque su
emisión sea anterior. Una observación anterior desaparecida permanece identificada;
su ausencia no presume una anulación. Las revisiones recibidas y sus efectos
contables se muestran por separado del estado actual de SAB. Los estados pendientes
o desconocidos producen tarea aunque la versión recibida coincida.

Los grupos distinguen fecha, moneda, origen, tipo, estado y magnitud: cabeceras,
aplicaciones, importes netos, caja/bancos y efectos del libro. Suman fracciones
exactas; un importe desconocido no se convierte en cero. El IVA forma parte del
total de tributos y no se suma dos veces. Los cobros derivados o reutilizados no
generan otro ingreso físico. El neto y el movimiento de caja se distinguen cuando
existe evidencia de desembolso de vuelto. Para incluir un movimiento físico, el
corte exige el contexto conservado por SAB y coteja el medio, la fecha, la moneda,
la dirección y el destino registrado. El efectivo debe corresponder al turno de
caja y el movimiento bancario debe corresponder a la cuenta del medio guardado.
Una reversión del movimiento solo se refleja en caja con fecha válida e importes
coherentes. El detalle del corte identifica el destino cuando conserva esa evidencia.

Cada corte admite hasta 367 días, 5.000 registros, páginas de 100 y 20 MiB de
registros. Una página no puede superar 1 MiB ni el manifiesto 2 MiB; exceder un
límite revierte toda la captura. Una página ausente o alterada impide presentar
cifras parciales. Estos límites son explícitos y no truncan silenciosamente datos.

La PWA conserva la identidad del envío antes del POST en una base IndexedDB
separada. Guarda solo siete campos: versión de esquema, usuario, empresa, clave,
fechas y vínculo de origen; son identificadores vinculables sin cifrar. No guarda
importes, motivos, credenciales ni resultados. Tras recargar permite consultar,
reintentar el mismo corte o cancelar con motivo, siempre con servidor; no reenvía
al reconectar. Antes de retirar la identidad verifica empresa, origen, intervalo,
id y huella del recibo. Un fallo de almacenamiento bloquea nuevas capturas.
El respaldo cifrado v6 incluye la identidad pendiente cuando se descarga con
la copia desbloqueada y autorizada.

Si SAB elimina una venta con sus cobros por la relación en cascada declarada,
el corte puede mostrar la imagen histórica de esos cobros. La pertenencia se
determina con el RIF y la generación del documento conservados en la misma
eliminación. El intervalo se aplica a la fecha del cobro. Las fracciones de
origen se presentan por separado del importe registrado. La evidencia queda
fuera de los totales del corte y conserva una identidad propia, incluso si
SAB reutiliza el número técnico del cobro. Los cambios independientes de un
cobro necesitan evidencia propia de su documento padre.

Con la captura V3 activa, el corte incluye las imágenes publicadas de pagos de
compra acreditadas para el libro al producirse el cambio. El intervalo se
aplica a la fecha del pago de cada imagen. Una reasignación entre compras puede
mostrar una imagen distinta en cada libro, con su propio identificador y huella.
Para mostrar una imagen anterior o una baja en cascada se exige una imagen
precedente publicada que conserve el mismo pago y la misma acreditación.
Las observaciones publicadas después de la activación pueden ser parciales.
El detalle conserva el importe registrado y su fracción exacta cuando existe.
La fila capturada carece de moneda e identificación del egreso, por lo que se
excluye de los totales y tareas del corte. El manifiesto sellado permanece
consultable después de revocar la acreditación o publicar hechos posteriores.

El corte compara los comprobantes de retención recibida de IVA e ISLR con
el efecto aplicado en el libro. Conserva el estado del comprobante al
capturar y cuenta los importes desconocidos como no verificables. El IGTF
cobrado tiene un grupo separado que no vuelve a sumar el efectivo del cobro.
Los cobros de IGTF reversados o sin evidencia suficiente quedan para revisión.

El corte conserva los desembolsos de vuelto que puede verificar
contra el cobro y el movimiento de SAB. Agrupa cada egreso en su moneda,
separado del ingreso bruto y del total neto. Un desglose que no se puede
verificar genera una tarea. Si la conversión deja un residuo, el corte exige
que el snapshot de SAB conserve la suma exacta y el ajuste correspondiente.
Si SAB conserva el reverso del cobro y el de sus desembolsos, el corte mantiene
el importe original y ajusta el total según la fecha de reversión y el fin del
corte. La selección de los egresos de SAB usa la fecha del cobro. Para los
cobros con IGTF y asiento vigente, el corte verifica los renglones de vuelto
contra las cuentas, monedas e importes guardados y los agrupa por fecha
contable. Si el cobro ya no está vigente y ambos asientos están contabilizados,
el corte verifica el egreso original y su contrapartida de reverso en las
fechas respectivas. En cobros ordinarios, el corte compara el desglose de
SAB con los renglones acreditados del asiento reservado para ese cobro y
su reverso contabilizado. Si no puede verificar el vínculo, abre una tarea
de revisión.

`GET /api/accounting/v1/companies/{id}/sab/ordinary-receipts-with-change/{payment}`
consulta un cobro ordinario sobre una factura de venta recibida y vigente.
Entrega el ingreso bruto, el neto, el desglose verificado en las monedas de
los egresos y una huella de la observación. Un componente fiscal vinculado
requiere su propio flujo. La consulta es de solo lectura.
La ruta `POST sab/ordinary-receipts-with-change/{payment}/propose` prepara
el asiento con permiso de liquidaciones, huella del origen y clave de
idempotencia. Para reversarlo, SAB debe conservar el reverso del cobro y
de todos los egresos originales. En la PWA se abre desde el movimiento de SAB
en el corte cuando falta verificar su asiento. La pantalla muestra el ingreso
bruto, el neto, la aplicación y el detalle de los vueltos antes de preparar el
borrador.

Las notas de venta se atribuyen por el RIF guardado al emitir o, para notas
históricas sin RIF, por el vínculo acreditado con una factura. Se consultan
los vínculos directos y los identificadores de las conversiones de varias
notas. Una factura vinculada que no pertenece al libro impide usar la
observación vigente. La base, el IVA, el total de impuestos y los totales
de la nota usan los importes exactos guardados por SAB y se agrupan fuera
de la facturación. El vínculo observado identifica la relación actual y
no acredita la fecha histórica de conversión. Las aplicaciones a la nota se agrupan
por fecha de cobro. Un cobro original con evidencia verificable contribuye
por su neto a Caja y bancos. Una aplicación reutilizada no añade efectivo.
En instalaciones sin la columna `sale_notes.issuer_rif` solo se incluyen notas
con factura atribuible.

La recepción de notas de venta usa `sab/sources/sale_notes` con la identidad
`sale_notes:{id}` y el tipo contable `sale_note`. Requiere el RIF histórico
coincidente y una generación UUID comprobable. La pérdida de atribución conserva
una incidencia sin copiar importes del nuevo emisor. La recepción guarda una
versión con sus importes exactos. La propuesta y validación de facturas están
reservadas a sus propios tipos. Al revisar o contabilizar una factura de SAB,
el módulo verifica los vínculos directos y múltiples. Un asiento contabilizado
vinculado a una nota impide contabilizar la factura hasta que su reverso también
esté contabilizado. La comprobación inversa bloquea el efecto de la nota
cuando encuentra una factura vinculada o una referencia directa cuyo documento
ya no está disponible. Conserva el bloqueo de la nota nativa durante la
comprobación, con el mismo punto de coordinación que usa la conversión de SAB.
La referencia textual de un asiento manual requiere revisión humana.

El asiento de una nota independiente se prepara desde su detalle. El usuario
elige una cuenta transitoria de activo y las cuentas para los componentes
observados. El libro conserva los importes exactos de origen, aplica la tasa
registrada y separa diferencias de redondeo. Enviar, aprobar y contabilizar
verifican otra vez la versión, la ausencia de conversión y las líneas. El
asiento no registra cobros, partidas de cliente ni un registro fiscal. El corte de conciliación identifica el asiento por la revisión exacta de
la nota y verifica sus líneas y el reverso contabilizado. Los efectos se
agrupan por fecha contable en su propio alcance. El corte identifica por
campo las diferencias en base, IVA, impuestos y total frente a la versión
contabilizada. Una nota vigente sin factura vinculada requiere revisión
si su asiento ya fue reversado dentro del corte. Una conversión observada
se conserva con la información de captura. Las aplicaciones examinadas
requieren un cobro directo con movimiento verificado o un anticipo comercial
contabilizado. Cuando un cobro proviene de una cotización o servicio técnico, el corte
distingue su anticipo verificado de la aplicación contable. La referencia
al anticipo exige una reutilización nativa única con el mismo cliente.
Desde el corte se puede preparar una aplicación íntegra o parcial en VES
o USD. Para un anticipo en USD sobre una nota en VES, se conservan la moneda
recibida, el importe aplicado en VES y la tasa del cobro de origen. Al contabilizar, se debita el valor en libros correspondiente
del anticipo y se acredita el de su cuenta transitoria. Cada lado se
prorratea sobre su propio remanente y se conserva el último céntimo en la
aplicación final. Una diferencia de valor requiere seleccionar la cuenta
de ganancia o pérdida de cambio. El reverso restaura el saldo del anticipo
y debe quedar contabilizado antes de revertir la nota.
El corte muestra los asientos, sus reversos y el importe pendiente por cobro,
sin volver a sumar el efectivo de origen. En una aplicación entre monedas,
el importe de la nota y el consumido del anticipo se conservan por separado.
El último parcial toma ambos remanentes. El reverso restituye el anticipo
en la moneda recibida.

Para un cobro directo, la propuesta usa el movimiento de caja o banco
conservado en SAB y acredita la cuenta transitoria del asiento de la nota.
La empresa selecciona la cuenta contable del destino observado. Un cobro
directo solo admite un asiento vigente dentro del tenant. El módulo coteja
la aplicación documental y el importe neto recibido en sus monedas.
El reverso requiere el reverso nativo del mismo movimiento global, incluso
si la fila del cobro ya fue eliminada. El corte conserva el movimiento y
enlaza el asiento y el reverso. Para convertir una nota con un cobro
contabilizado, se reclasifica primero el valor de la cuenta transitoria a
un anticipo del cliente en la moneda documental de la factura. La
reclasificación permite revertir el asiento de la nota y contabilizar la
factura, conservando el movimiento de caja. El anticipo solo puede
compensarse con la factura que reutilizó el cobro en SAB. El corte
identifica la reclasificación y el importe compensado. Cuando el cobro de
la nota provino de un anticipo comercial, el reverso de la aplicación
restituye el saldo original del anticipo. Si SAB vincula la nota a una
factura, la compensación de ese anticipo se restringe a la deuda de esa
factura y se coteja con la copia nativa del cobro. Si la factura está en
VES y el anticipo comercial en USD, el editor pide el importe de cada
partida. SAB comprueba la proporción acumulada contra el cobro original
y aplica el remanente exacto en el último parcial. El asiento conserva
cada moneda original, reconoce la diferencia entre los valores en libros
en la cuenta de cambio seleccionada y permite revertir ambos saldos.
La conciliación informa el importe documental en VES y conserva el cobro
original en USD en su registro de origen.

SAB guarda la empresa emisora y el cliente al crear un cobro nuevo de
cotización o servicio técnico. Con esa evidencia el corte puede atribuir
un cobro aunque todavía no exista una factura ni una nota de venta. Para
cobros históricos, el corte usa una conversión atribuida cuando existe.
Una contradicción con el RIF guardado deja el cobro fuera de los importes
vigentes del libro.

Para cobros de cotizaciones y servicios técnicos, el corte coteja las
aplicaciones en facturas y notas atribuidas con el identificador del cobro,
su propietario y los valores guardados por SAB. Si una factura reutilizó
el pago de una nota, el corte conserva esa segunda aplicación dentro del
vínculo de la nota. Las aplicaciones reutilizadas no suman efectivo. Cuando el movimiento
original es verificable, el corte conserva su identificador nativo, destino
de caja o banco, moneda, importe exacto y fecha de reverso acreditada. Si
hay varios movimientos candidatos, el corte abre una revisión y deja el
importe fuera del total verificable.
Una discrepancia o más de una aplicación activa abre una tarea de revisión.
Para las aplicaciones de factura, la evidencia incluye el cotejo de sus
asociaciones contables dentro del corte. El corte coteja el movimiento original con el asiento contabilizado de
anticipo. Verifica la empresa, la fecha, la evidencia congelada y los
renglones contabilizados. Si la evidencia de SAB y el
reverso contabilizado coinciden, el corte conserva ambos asientos y el cobro
queda en cero. El cotejo se conserva aunque la fila comercial se haya
eliminado. Si falta evidencia o hay una discrepancia, la referencia del
asiento queda disponible para revisión.

La API de anticipos comerciales utiliza
`/api/accounting/v1/companies/{company}/sab/commercial-advances/{origin}/{payment}`.
La consulta requiere el permiso de liquidaciones y devuelve la huella de la
evidencia vigente. `POST .../propose` requiere la misma huella, una clave de
idempotencia, un tercero coincidente y las cuentas de movimiento de caja o
banco y del auxiliar de clientes. La propuesta es un borrador sujeto al
flujo de revisión, aprobación y contabilización del libro. El resultado
se recupera con la acción `commercial.advance.propose`. Antes de reversar
el anticipo, se reversan sus aplicaciones contables. El reverso exige que
SAB conserve la evidencia del mismo movimiento, destino e importe, aunque
SAB haya eliminado la fila comercial después de registrar su reversión.

Si una nota observada en el corte anterior deja de estar disponible para el
libro, el nuevo corte conserva su antecedente y abre una tarea de revisión.
La observación anterior queda fuera de los importes vigentes del corte.

El estado contable de un cobro o pago conserva los importes aplicados
hasta el fin del corte. Un reverso contable posterior se identifica
como observación fechada. La fila nativa de SAB y el estado de los
vínculos de tesorería se observan al capturar y pueden reflejar cambios
posteriores al período evaluado.

Los documentos asociados a saldos de apertura se incluyen por fecha de
contabilización de la apertura, sus aplicaciones y sus reversos. Los
documentos que respaldan otras partidas también se incluyen en los días
de aplicación o reverso contable. La asociación documental
corresponde al vínculo observado al capturar. El saldo por moneda original
y en VES se reconstruye al fin del corte a partir de la apertura y sus
aplicaciones contabilizadas, considerando la fecha contable de cada reverso.

El corte incluye los reversos contabilizados en el intervalo aunque la emisión y
el asiento original sean anteriores. Conserva ambos vínculos y agrupa cada
asiento por su propia fecha. Para determinar si un documento tenía un
asiento vigente, compara la fecha contable del asiento y de su reverso
con el fin del corte. Para ventas y compras de SAB recibidas con un
evento fiscal en el intervalo, conserva la huella del snapshot fiscal y el
resultado de cotejarlo con el asiento y su reverso. La cabecera nativa
atribuida se compara con la validación fiscal congelada en su moneda
original. Para USD se conservan la tasa observada y la tasa revisada.
Las diferencias de cabecera generan una tarea. En ventas con revisión
coincidente, el corte coteja los grupos de IVA guardados por SAB después de
distribuir descuentos. La afectación del renglón permite distinguir una base
exenta de una exportación cuando el tratamiento es inequívoco. La huella y
los importes se conservan en el corte. El detalle ausente, sin verificar o
incompleto genera una tarea aunque coincidan los totales de la cabecera. Para compras, el corte usa los renglones exactos de
la observación acreditada que corresponde a la revisión fiscal, con la
huella de esa observación. En compras con descuentos de cabecera, el
corte reconstruye el desglose por alícuota con el factor proporcional
de la base gravada, cuando las bases acreditadas, el descuento y el
IVA ajustado concilian exactamente. Conserva los importes originales,
el factor y los grupos resultantes. Si un cargo de cabecera concilia
con el valor comercial y queda fuera de las bases de IVA observadas,
el corte conserva su importe por separado y mantiene pendiente su
clasificación fiscal. Los suministros sin IVA verificable y los ajustes
sin asignación demostrable quedan pendientes de cotejo. Una comparación que requiere
revisión genera una tarea. El resumen de importes fiscales en VES agrupa por
fecha fiscal, tipo, perfil y estado. El estado de los asientos y reversos
usa la fecha contable hasta el fin del corte. El manifiesto conserva un
anexo de IVA derivado de las validaciones congeladas de ventas y compras
de SAB incluidas. Agrupa por lado, perfil fiscal y mes, con detalle por
alícuota, tratamientos de bases no gravadas, importes sin clasificación y
diferencias de redondeo. La descarga `vat-annex.csv` verifica el corte
conservado e incluye el intervalo, el RIF y la huella de su manifiesto.
Los cortes anteriores a la incorporación del anexo conservan su evidencia
original. La descarga `vat-comparison.csv` contiene evidencia por
documento, alícuota y ajuste. Conserva las huellas del corte y de los
registros, y representa cada importe por numerador y denominador. La
columna decimal se completa cuando admite representación exacta. El resumen de todo el libro fiscal se consulta
en el registro correspondiente. El corte conserva por separado las
cifras del registro fiscal y las observaciones de los asientos. Si el IVA
quedó incorporado al costo, la base y el IVA quedan sin cotejo independiente.
Los créditos restan y las anulaciones verificadas aportan cero al total
vigente.

El corte incorpora también los comprobantes de retenciones emitidas y las
recibidas registradas manualmente. Conserva la dirección, la factura, la
contraparte, el detalle del comprobante y los asientos de aplicación y
reverso. Los importes entran en la columna contable cuando el asiento y su
aplicación se verifican. El estado contable se calcula al final del
intervalo. Un asiento contabilizado después de esa fecha genera una
tarea de revisión. Su aplicación queda fuera del corte anterior. Un reverso posterior queda como evidencia fechada sin cambiar el
estado aplicado del corte anterior. Si falta un comprobante nativo comparable, el
corte conserva una tarea para acreditar esa evidencia. Las previsiones
quedan fuera de los importes efectivos. La descarga
`GET sab/reconciliations/{id}/retention-annex.csv` verifica todas las páginas
selladas antes de emitir el anexo. La PWA compara la huella SHA-256 del CSV
con la respuesta de SAB antes de guardarlo.

Cuando el sello conserva el porcentaje de retención, el corte lo compara con
la fracción exacta del comprobante contable. Ambos valores se muestran en el
detalle y en la última columna del CSV. Los porcentajes quedan fuera de los
totales de importes del corte.


Para cobros vigentes con IGTF, la conciliación usa la fecha del cobro en
SAB y la fecha del asiento en el libro. El corte anterior al asiento deja
pendiente el cotejo contable. Cuando el asiento ya está contabilizado y sus
líneas coinciden con el plan conservado, una diferencia de fechas se registra
como tarea con la justificación del asiento. Si el cobro ya está reversado
en SAB, la conciliación puede recuperar el asiento y su reverso del libro.
Verifica la huella de la liquidación, el plan de líneas y su inversión antes
de proyectar cada movimiento en su fecha contable. El lado de SAB coteja
el cobro, la aplicación derivada y la fila del impuesto con los documentos
atribuidos y los importes exactos de la liquidación. Exige la evidencia
coincidente de la reversión del cobro y de su aplicación. Cuando coincide,
proyecta el IGTF fiscal por fecha de pago y reversión. La prueba usa las
filas conservadas observadas durante el corte, con comprobaciones de
identidad e importes. La continuidad de cambios intermedios y los movimientos
de efectivo requieren evidencia propia. Una discrepancia conserva la tarea
de revisión y deja fuera los importes fiscales de SAB.

Los ajustes IGTF documentales se seleccionan por fecha de registro,
reversión o devolución relacionada. Para un ajuste seleccionado se consulta
el historial de devoluciones hasta el fin del corte. El detalle conserva
los subtotales verificados de devoluciones vigentes y reversadas en la
moneda del documento. Una devolución sin cotejo impide presentar como
verificada la diferencia entre el ajuste y los importes devueltos. Una reversión posterior al cierre se conserva como evidencia
fechada y el ajuste queda en revisión. El estado observado en SAB se conserva
como dato de la captura, sin atribuirlo a una fecha histórica. Cuando el
mismo corte contiene una devolución de IGTF cotejada con su asiento, el
ajuste conserva el vínculo, la huella de la devolución y la referencia del
asiento y su reverso. Pueden existir varias devoluciones por ajuste. La
lista refleja los efectos verificados en ese corte y el ajuste conserva su
tarea de revisión contable. El desembolso aparece una sola vez en los
totales de caja, bajo la devolución. Si una devolución verificable en SAB
pertenece al corte y su asiento sigue pendiente, el ajuste se muestra aunque
sea anterior al intervalo. El saldo del ajuste permanece indeterminado hasta
cotejar esa devolución. Los nuevos asientos de devolución conservan la evidencia
del reconocimiento original del IGTF y de su medición en VES. El corte verifica
la huella y las líneas contabilizadas. Para asientos históricos sin esa
evidencia, el corte mantiene la comprobación fiscal pendiente. El ajuste
muestra por separado los importes vigentes y reversados del pasivo de IGTF
verificado en VES y las devoluciones cuyo importe contable queda pendiente.

`capture_complete` acredita que se conservó el conjunto acotado, mientras que
`comparison_complete` permanece falso. Faltan los demás orígenes y anexos fiscales.
Las capturas programadas conservan el mismo alcance parcial. Justificar una diferencia o
igualar totales no certifica la conciliación integral ni sustituye los controles
de cierre. RF13 y la aceptación de V1 siguen pendientes.

`ReconciliationIntegrationTest.php` usa transacciones raíz reales en la base
temporal exclusiva. Comprueba consistencia ante otra conexión, versiones,
procedencia de pagos, fracciones, paginación, límites, inmutabilidad, secuencia,
vínculo congelado y evidencia recuperada incompleta. El harness
`reconciliation_browser_smoke.cjs` usa datos ficticios en el clon privado y el
compilado de AWS: captura, respuesta perdida, IndexedDB real, empresa distinta,
recibo incorrecto, móvil y reconexión sin envío automático.

### Revisión y confirmación de tareas

`GET companies/{company}/sab/reconciliation-tasks/{id}` presenta la evidencia
original, el tratamiento vigente y la historia verificada. Los POST del mismo
recurso en `/review` y `/confirm` exigen permisos `review` y `audit`, verificación
crítica reciente, `If-Match`, identidad de operación y las huellas del manifiesto
y del registro revisados. Administrar la empresa no concede revisión contable.
Las acciones recuperables son `source.task.review` y `source.task.confirm`.

Una revisión conserva clasificación, motivo, actor, secuencia, versiones y
evidencia en una decisión inmutable enlazada con la anterior. La tarea es una
proyección que se comprueba frente a esa cadena; modificar solo su estado o
motivo no acredita una revisión. Los manifiestos conservan su contenido y sus
diferencias originales. Las clasificaciones disponibles son investigación,
acción pendiente y excepción explicada; ninguna equivale a resolver la diferencia.

La confirmación exige una decisión expresa sobre el último corte del mismo
vínculo e intervalo, conservado después de la revisión. Compara cobertura,
identidad, fecha, moneda, tipo y magnitudes evaluadas. El conteo de reversos
cotejados puede variar entre capturas del mismo alcance. La confirmación exige
que el registro siga presente y que sus diferencias estén corregidas. Un registro que desapareció,
salió del intervalo o conserva importes desconocidos no prueba una corrección.
Cambiar las dimensiones del caso requiere documentar su tratamiento; no se
presenta como una corrección comparable. Mientras un pago carezca de vínculo
contable revisado, su diferencia continúa pendiente.

La confirmación acredita lo observado en ese corte y no se sobrescribe. Un
problema detectado después genera su propia tarea. Los recibos históricos
verifican la decisión sellada hasta su versión, sin exigir que la proyección
actual permanezca igual después de otra revisión legítima. Una tarea admite
hasta 100 decisiones conservadas; el límite no borra historia.
La decisión sella también la clave, acción y usuario del envío. Consultar o
reintentar un recibo comprueba esa identidad y el digest de su solicitud; copiar
un recibo bajo otra clave no confirma otra operación. La verificación retiene
en memoria el corte original y como máximo un corte adicional.

La PWA reserva doce metadatos en un registro IndexedDB separado antes del POST:
identidad de cuenta/empresa/tarea, versión, acción, clave y referencias/huellas
de los cortes. No persiste el motivo, la clasificación, importes, credenciales
ni el recibo. Ante una respuesta incierta permite consultar o cancelar; no
reconstruye ni reenvía el formulario. Resolver una identidad desde otra pestaña
no rehabilita un formulario ya enviado. Los textos todavía no enviados se
protegen al navegar o bloquear la sesión. El respaldo cifrado v6 conserva las
identidades pendientes de estas decisiones.

Las decisiones, su proyección, auditoría y recibo se guardan en una sola
transacción. No reciben documentos ni crean o revierten asientos. Los controles
de cierre actuales siguen usando su revisión y constancias propias; documentar
estas tareas no certifica por sí solo la conciliación integral.

El harness de tareas exige ocho códigos de recuperación ficticios disponibles
antes del primer inicio de sesión. Comprueba el almacenamiento de la identidad
dentro de la intercepción, antes de enviar el POST, y los códigos específicos
de rechazo de MFA, versión, identidad y permisos. No ejecutar con usuarios reales.

### Vínculos revisados de aplicaciones y caja

`GET companies/{company}/sab/payment-matches/{kind}/{id}/{purpose}` presenta
el pago vigente, sus asociaciones, reservas, decisiones y candidatos. `kind` es
`sales` o `purchases`; `purpose` es `application` o `cash`.
`POST .../{purpose}/link` y `POST .../{purpose}/unlink` exigen permisos de
auditoría y revisión, MFA reciente, `If-Match` para la reserva del origen,
versión y huellas de ambos extremos y clave de idempotencia.

Una asociación de aplicación relaciona un pago nativo con una
`SettlementAllocation` del mismo documento, tercero, moneda y dirección.
Admite divisiones y agrupaciones M:N con fracciones positivas exactas
`{n:string,d:string}` de hasta 128 dígitos por operando; las sumas normalizadas
tienen un límite explícito de 256. No se iguala un tercio con un decimal
conservado de doce posiciones: el residuo sigue visible y genera tarea.

La asociación de caja relaciona por separado el movimiento físico con una
`Settlement`. Requiere un único `global_payments` con contexto histórico v2,
método, moneda, dirección, fecha y destino coherentes. Los hijos derivados,
aplicaciones reutilizadas y movimientos revertidos no generan otra recepción.
El revisor debe identificar el destino concreto de SAB y la cuenta contable,
confirmar su correspondencia y conservar una referencia de soporte por vínculo.
Coincidir en ser caja o banco no prueba que sean el mismo destino. Esta
atestación no crea un mapa automático entre cuentas. Las fechas diferentes
requieren explicación y siguen identificadas en las capturas.

Esta comprobación de caja consulta el movimiento vigente. En PostgreSQL, el
perfil de captura 4 conserva campos seleccionados del método y del reverso
en las imágenes de `global_payments`, incluidas sus fracciones registradas.
También conserva el identificador de transacción en eventos de cobros,
pagos a proveedores y movimientos. Compartir ese identificador acredita
que los cambios ocurrieron en una misma transacción de la época. Atribuir
el movimiento a un documento requiere además verificar el tipo y el ID
del pago y la generación del documento en los eventos correspondientes.
Una instalación con una época activa conserva su perfil y las huellas previas.
El corte histórico de cobros conserva el destino registrado cuando la
inserción del cobro y un único movimiento de tesorería se publicaron en la
misma transacción, la factura se atribuyó al libro y los datos del movimiento
coinciden con el cobro. La evidencia visible en el corte queda fuera de los
totales. Los cobros derivados, movimientos duplicados y cambios separados
quedan sin esa vinculación. Para un pago a proveedor, el corte exige además
una acreditación de compra observada en el cambio y la moneda del documento
bloqueado en la transacción. Si SAB elimina el pago y registra el reverso
del movimiento en esa misma transacción, el corte identifica el destino
reversado cuando las revisiones publicadas son consecutivas y las fracciones
del reverso coinciden con el importe original acreditado. El corte conserva
esa evidencia fuera de los totales. El cambio de destino de un movimiento
vigente exige su propia acreditación histórica.

Cuando SAB registra el reverso de un cobro, el detalle puede conservar el
destino del cobro original si la cadena publicada mantiene el mismo documento,
la misma generación y los mismos datos financieros del cobro. La referencia
identifica el movimiento original. El efecto de caja del reverso requiere
evidencia independiente.

Cada decisión conserva dos instantáneas y sus huellas, cadenas de versiones
de ambos extremos, importe y reservas exactas, autor, motivo y operación
sellada. Eventos inmutables, reservas, auditoría y recibo se guardan en una
transacción, después del bloqueo del libro. Asociar o desvincular no modifica
pagos nativos, aplicaciones financieras, asientos ni saldos. Una reserva
obsoleta o no verificable permanece hasta una desvinculación explícita, incluso
si el origen desaparece o un asiento se revierte.

La aplicación documental conserva su validez si el documento, el tercero, la
moneda y el pago aplicable mantienen su evidencia y solo cambia la comprobación
de caja. El corte conserva la huella de esa comparación y el recibo original.

Las capturas nuevas congelan los prefijos de ambas cadenas. Un vínculo
posteriormente retirado no altera un corte histórico; su consulta reconstruye
los eventos hasta las versiones conservadas y comprueba el conjunto completo
y las sumas. Las decisiones posteriores no reescriben el pasado. Cada extremo
admite hasta 1.000 decisiones; la evaluación limita referencias acumuladas y
memoria y revierte toda captura que exceda sus límites.
La comprobación acredita el estado observado al leer/capturar. No afirma
detectar modificaciones transitorias que SAB revierta entre observaciones;
el registro continuo de eventos del origen sigue pendiente.

Ese registro requiere un outbox propio dentro de las transacciones nativas.
La creación debe capturarse al terminar `Facturalo::saveWithinTransaction`,
después de sus partidas y snapshots; la edición, al terminar
`updateWithinTransaction`. Los retornos idempotentes de notas no deben producir
otro evento de creación. También deben cubrirse expresamente las transiciones
de `NoteAnnulment`, los cambios de estado externos a Facturalo, los controles
fiscales posteriores de HKA y la eliminación. El observador de `Document` no
cubre ese conjunto: recibe una creación incompleta y las anulaciones usan
escrituras silenciosas. Insertar desde `afterCommit` tampoco conserva atomicidad.

La atribución histórica también necesita un contrato explícito. `documents`
conserva `issuer` y establecimiento históricos, pero no `company_id`.
`Company::active()` consulta la primera empresa actual; no demuestra quién
emitió un documento anterior. El lector contable verifica hoy el RIF del libro
contra la empresa vinculada actual, sin acreditar el `issuer` histórico de cada
documento. Esa atribución sigue pendiente: un RIF ausente o inconsistente no debe
convertirse en una pertenencia histórica confirmada. Un tenant sin instalación
contable debe continuar operando; la cobertura del futuro outbox comenzará con
su instalación, sin presentar antecedentes previos como eventos ya capturados.

El consumo tendrá identidad estable, aislamiento tenant y orden causal probado,
conservando los eventos aunque todavía no exista un libro vinculado. No debe
atribuir una recepción revisada a un contador ni crear efectos financieros por
consumir evidencia nativa. Una eliminación conserva su antecedente y ausencia;
un estado de anulación pendiente no acredita la anulación completada. La
aceptación de ese flujo, todavía pendiente, requiere rollback exterior,
cambios A→B→A, repeticiones, concurrencia, controles fiscales posteriores,
eliminación y dos tenants con identificadores coincidentes. El outbox de emisión
HKA tiene otra finalidad y no sustituye este contrato contable.

La PWA conserva trece metadatos cerrados por cuenta, empresa, pago y ámbito
antes del POST. Identifican acción, clave, extremos, versiones y huellas, sin
importes, motivos, soporte, credenciales ni recibos. Ante una respuesta incierta
solo consulta o cancela esa identidad. No reconstruye el cuerpo ni lo reenvía
al recargar, reconectar, renovar MFA o resolverlo desde otra pestaña. El
formulario permanece en memoria y exige confirmación explícita. El respaldo
cifrado v6 puede incluir esta bitácora.
La desvinculación muestra el extremo y la moneda conservados en el vínculo,
aunque el origen vigente haya cambiado.

`PaymentMatchIntegrationAssertions.php` verifica los límites de ambos extremos,
M:N, residuos periódicos, destino explícito, reservas obsoletas, reversos,
inmutabilidad y prefijos de capturas históricas.
`payment_matches_browser_smoke.cjs` prepara solo datos marcados como ficticios
en el clon privado y usa IndexedDB real, dos pestañas y respuestas perdidas.
No ejecutar estas fixtures con usuarios o datos operativos reales.

### Programación diaria: autorización y ejecución delegada

La arquitectura de V1 exige un manifiesto diario y otro a petición del contador.
La programación dispone de calendario validado, almacenamiento aislado por
libro, autorizaciones y eventos inmutables, y reloj operacional UTC. La API y
la PWA permiten consultar, configurar y revocar la autorización delegada.
El ejecutor, el comando nativo y el historial de ejecuciones están implementados.
El despacho automático sigue desactivado por defecto y ningún libro recibe una
autorización predeterminada. `scheduler_enabled` expresa la configuración del
despacho, no la actividad real del programador. La PWA identifica esa diferencia
y presenta las observaciones conservadas por separado.

`GET sab/reconciliation-schedule` presenta el plan, la fecha de referencia
de SAB en Caracas, el vínculo de origen y todas las decisiones verificadas.
`POST sab/reconciliation-schedule/configure` exige `If-Match`,
`Idempotency-Key`, `binding_hash`, `plan`, `reason` y `consent: true`.
El cuerpo del plan acepta exclusivamente `daily_time`, `include_previous_day`,
`recent_months` y `historical_months`. El servidor normaliza su formato y zona.
`POST sab/reconciliation-schedule/revoke` exige la identidad y huella de la
autorización vigente, además de versión, identidad de operación, motivo y
consentimiento. Revocar conserva las decisiones y los cortes anteriores.

Estas decisiones nuevas exigen usuario nativo activo, permisos `company`,
`integration` y `audit`, y segundo factor reciente. Se bloquea el libro antes
de leer el estado; usuario, membresía y concesión MFA se comprueban con lecturas
actuales. El vencimiento vuelve a comprobarse después de adquirir el bloqueo.
La verificación y confirmación MFA usan el mismo orden usuario → seguridad →
concesión para evitar un cruce con la clave foránea del usuario.

La definición conserva el usuario delegado y distingue la ejecución
iniciada por el sistema de una acción manual. No almacena credenciales ni
contabiliza movimientos. El historial admite cien decisiones; las nuevas
configuraciones se detienen en la número noventa y nueve para conservar la
última plaza de revocación. No se elimina el historial para habilitar otro plan.

Los recibos `source.schedule.configure` y `source.schedule.revoke` se verifican
contra el evento inmutable y su prefijo histórico. Pueden recuperarse aunque
cambien el plan, el vínculo o los permisos de administración; siguen exigiendo
usuario activo y auditoría de ese libro. Cancelar un envío ya confirmado
devuelve su recibo y no revoca el plan. Una cancelación nueva exige MFA reciente
y conserva una decisión que impide ejecutar un POST tardío.

La ruta `/contabilidad/conciliacion-sab/programacion` conserva una identidad de
envío por cuenta y libro antes del POST. IndexedDB guarda diez metadatos, incluida
la huella del pedido; no guarda el plan, el motivo, el cuerpo, el recibo ni los
tokens. Tras recargar permite consultar o cancelar; no reconstruye ni reenvía.
Una huella ajena o un fallo de almacenamiento conserva la identidad pendiente.
Renovar MFA requiere confirmar expresamente la siguiente acción. El respaldo
cifrado v6 puede conservar la identidad pendiente de programación.

El plan permite observar el día anterior y, opcionalmente, de cero a doce meses
recientes y hasta cuatro meses adicionales anteriores o en curso. Cada mes
conserva sus límites completos para comparar recapturas; el día anterior tiene
su propio alcance. Son hasta diecisiete capturas independientes, no una única
vista transaccional global. Un mes demasiado grande no se divide ni se omite
silenciosamente. La autorización y cada slot deben rechazar meses adicionales
futuros antes de ejecutar.

El calendario usa Caracas; las reservas y horas operacionales usan UTC explícito
para no depender de la zona del proceso. Una ejecución atrasada debe conservar
su hora prevista y su lectura real, sin inventar un estado observado en el
pasado. Las claves son estables por conexión lógica, libro, autorización, día y
partición; la pertenencia al plan autorizado debe comprobarse antes de ejecutarlas.
La huella de conexión lógica no detecta una restauración sobre el mismo
endpoint: el flujo integral de restauración todavía requiere su revisión y
epoch operacional.

Cada fecha sella el conjunto completo de particiones, sus identificadores,
intervalos y claves de operación, y se enlaza con la fecha anterior de esa
autorización. Planificar recupera fechas contiguas hasta un límite por llamada;
no salta un día para ocultar un fallo. Se conservan hasta cuatro mil fechas
por autorización. La misma partición reutiliza su identidad aunque cambien el
intento, el proceso o la hora de lectura.

Los intentos tienen eventos inmutables, una reserva de cinco minutos y un número
de época creciente. Publicar exige que la reserva y la autorización sigan
vigentes, con usuario nativo, membresía, libro y vínculo comprobados bajo bloqueo.
Una reserva vencida o reemplazada no puede publicar ni sobrescribir al intento
siguiente. Captura, páginas, tareas, auditoría, recibo y confirmación se conservan
en una sola transacción. Un fallo revierte ese conjunto. Si se pierde la respuesta
después del COMMIT, se recupera el recibo verificado de la misma identidad.

Los fallos transitorios admiten hasta cinco intentos automáticos con espera
creciente. Los fallos de negocio, autorización y evidencia requieren revisión;
los intervalos terminados en fallo solo se retoman mediante una petición expresa
del operador. Los diagnósticos que impiden planificar un libro se conservan en
auditoría como hechos del sistema, sin inventar una acción humana. Las capturas
delegadas no usan el endpoint de cancelación de capturas manuales.

`GET sab/reconciliation-schedule/days` acepta `authorization_id` y `page`, con
diez fechas por página. Su resumen verifica el control de intentos, pero mantiene
`full_capture_evidence_checked: false`; cuando todos figuran confirmados devuelve
`state: recorded` y `complete: null`. El detalle `.../days/{id}` comprueba los
recibos, páginas y evidencia de cada partición confirmada. Solo ese detalle puede
devolver `complete: true` para el conjunto esperado. Ambos mantienen
`comparison_complete: false`: completar capturas no certifica la conciliación.
La PWA muestra estados pendientes, en curso, interrumpidos, con reintento, fallidos
y confirmados, sus horas previstas y observadas, y el enlace a cada corte.
Los planes anteriores y sus cortes siguen consultables después de reconfigurar
o revocar. Cambiar empresa, usuario, sesión o conexión descarta respuestas tardías.

La comprobación de prefijos diarios reutiliza únicamente definiciones inmutables
ya verificadas dentro del mismo snapshot raíz, por tenant y libro. No conserva
proyecciones ni permisos; un COMMIT, rollback o reintento obtiene otra identidad.
Los savepoints no publican pruebas en esa caché y agregar días la invalida.
La comprobación incremental de un recibo histórico no depende de que los días
posteriores estén íntegros; el escaneo de la programación completa sí los exige.

El operador puede ejecutar un libro usando el selector nativo de SAB:

```sh
php artisan tenancy:run accounting:reconciliation-schedules --tenant=ID_TENANT --option=company=UUID_LIBRO --option=limit=3 --option=parts=51 --option=automatic=0
```

Para retomar fallos revisados, agregar `--option=retry-failed=1` a esa ejecución
manual. `automatic` y `retry-failed` aceptan exclusivamente `0` o `1`; la ejecución
automática no acepta forzar fallos. Hyn exige el formato `clave=valor` y no propaga
el código de salida del hijo: también debe revisarse su resultado JSON y la
auditoría persistente del libro.

Con `ACCOUNTING_RECONCILIATION_SCHEDULES_ENABLED=true`, el proveedor del módulo
registra una tarea por minuto con el programador nativo de SAB y exclusión de
solapamiento de quince minutos. Requiere la configuración operativa habitual del
programador de SAB. Instalar el módulo no modifica el crontab ni activa ese flag.
Los ensayos privados seleccionan expresamente un único tenant y libro ficticios;
no ejecutan el programador global de SAB sobre la copia de datos.

La captura a petición del contador exige `reconcile` y `audit`, sin conceder
administración de integración. Configurar o revocar la delegación conserva los
permisos más estrictos indicados arriba. El listado y el manifiesto distinguen
un corte a petición de otro iniciado por el sistema.

Las pruebas puras de calendario/reloj y el caso de SQL/UTC se ejecutan sin datos
operativos. Una MySQL desechable adicional con configuración equivalente y
datadir temporal acelera las comprobaciones de transacciones y caída del
proceso de aplicación. Esto no sustituye pruebas de pérdida del host,
almacenamiento persistente o respaldo/restauración.
Las pruebas de autorizaciones agregan revocación concurrente de MFA, vencimiento
tras un bloqueo, permisos actuales, recibos históricos, auditoría atómica y la
última plaza de revocación. La aceptación de navegador usa solo el clon privado
aislado, datos ficticios, IndexedDB real y dos pestañas.


### Cotejo de cobros con IGTF en un corte sellado

Una conciliación manual con una huella fiscal válida coteja los importes
documental y en VES del impuesto con la fuente conservada en los asientos
contabilizados de los cobros seleccionados. Usa la imagen publicada al sellar
el punto y verifica la continuidad de los vínculos y el RIF del libro. La
conciliación conserva los dos importes y distingue coincidencias, diferencias
y evidencia insuficiente. Los casos pendientes generan tareas de revisión.
Se admiten hasta 250 cobros contabilizados por cotejo.

Los totales generales siguen usando la captura contable. Este cotejo no
reconstruye todos los saldos fiscales o de tesorería al cierre del período.


### Conciliación conservada en el cierre

La revisión del período incorpora el último corte verificado de la empresa
y el vínculo vigente con SAB cuando el intervalo coincide por completo.
La huella del corte, las tareas generadas y el punto fiscal, si está
disponible, forman parte de la revisión que confirma el contador. Los estados de las tareas se verifican
contra sus decisiones y quedan ligados a la revisión mediante un conteo por
estado y una huella. Si llega un corte nuevo o cambia el tratamiento de una
tarea de ese corte antes de confirmar, SAB pide renovar la revisión. La versión de cierre conserva el corte que se confirmó. El papel
de trabajo y las justificaciones del período se siguen registrando en el cierre.


### Fechas de reverso de retenciones

El corte registra por separado el reverso de SAB y el reverso contable en
sus respectivas fechas. La magnitud **Reversos de retenciones** conserva
en moneda de factura el importe aplicado que se reversó. Es un efecto
negativo separado del comprobante y de caja. Si SAB deja en cero el importe
vigente, el corte usa la evidencia del importe anterior que dejó el reverso
y comprueba su consistencia con el snapshot exacto disponible. Una ausencia o
inconsistencia deja el importe sin verificar. Si SAB observó el reverso
después del corte, se marca pendiente la comprobación del estado anterior.


En conciliaciones con punto fiscal sellado, el detalle conserva además el
estado de la retención en el instante sellado cuando la factura y el
comprobante se verifican sin interrupciones. El punto puede usar una
inserción publicada o la línea base de retenciones y facturas asociadas que
se conserva al activar una época fiscal nueva. Su huella se incorpora al
recibo fiscal para cotejarla después de una restauración. Las épocas ya
activas y los recibos previos siguen válidos; los estados sin historial
verificable quedan pendientes, al igual que un cambio de identidad de la
factura o una secuencia pendiente. La observación actual y los totales
mantienen su base de cálculo. **Aplicaciones en el punto fiscal** conserva
en otra magnitud el efecto aplicado en el instante del sello, con la moneda
de factura publicada. El libro conserva su saldo aplicado al cierre de la
fecha contable. Los importes sin continuidad o inconsistentes con su fracción
exacta permanecen sin verificar. El anexo distingue estas cifras de la
retención original y de su reverso.

Al verificar una recuperación con `accounting:verify-recovery`, los controles
externos incluyen la huella del inventario inicial de retenciones y la
cantidad y huella de los recibos fiscales vinculados. Si falta un recibo
conservado, los controles recuperados difieren. Un inventario incompleto
bloquea la verificación. El cotejo usa la identidad original de la captura.
El cambio de identidad del servidor o de la base mantiene bloqueada la
publicación hasta aplicar la autorización de recuperación.

La prueba de recuperación PostgreSQL del corte fiscal reproduce el balance
de comprobación, abre el soporte privado y compara el anexo de retenciones,
el anexo de IVA y su cotejo detallado antes y después de restaurar.
Los CSV de IVA conservan el contenido y la huella SHA-256 de descarga.


Los sellos fiscales nuevos conservan un inventario adicional con el número,
fecha, moneda, base imponible, base de retención e importe del comprobante.
Su huella forma parte del recibo y de la verificación de recuperación. La
conciliación y el anexo lo muestran cuando la factura y la retención
conservan su identidad verificable. Una moneda diferente o un importe
inconsistente genera revisión. Los recibos previos a esta captura no se
reescriben ni adquieren campos que no se conservaron al sellarlos.

Si SAB publica la eliminación de una retención después del sello fiscal, el corte conserva
el comprobante y los importes observados en el sello cuando puede verificar su identidad
y la secuencia de cambios. La observación actual queda vacía y el CSV separa esa
evidencia del asiento contable. El sello acredita el estado observado en su fecha.
