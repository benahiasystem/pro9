# Acreditación revisada de compras de SAB

## Problema y alcance

Las compras nativas de SAB no conservan un comprador histórico que permita
demostrar su pertenencia a un libro contable. La empresa configurada hoy en
el tenant no acredita retrospectivamente una compra. Por eso, este módulo
separa la observación privada, la decisión revisada y el efecto contable.

La acreditación humana conserva su clasificación `reviewed_claim` y
`native_buyer_recorded: false`. No modifica la compra de SAB ni inventa un
comprador nativo. Tampoco recibe documentos, crea terceros, contabiliza,
asocia pagos o cambia saldos por sí misma.

El circuito se realiza en **SAB → Revisión privada de compras** con las
credenciales de SAB y la empresa seleccionada. Desde la revisión se prepara
el caso, se adjunta un soporte y se confirma la decisión con MFA vigente.

## Base implementada

- `PurchaseClaimReviewService` prepara un caso privado. Su observación sella
  identidad del tenant, libro y vínculo, UUID nativo, cabecera, partidas de
  productos y suministros, y huellas de los JSON pertinentes. Los pagos no
  alteran la identidad de esta observación. La captura tiene límites explícitos
  y rechaza el conjunto completo si los supera.
- El acceso privado exige un administrador nativo de SAB activo y sin bloqueo,
  además de los permisos contables de empresa, integración, revisión, soportes
  y auditoría. Las mutaciones vuelven a comprobar autoridad y MFA vigente
  después de esperar los bloqueos.
- Los soportes pertenecen al caso privado y al libro. Se analizan y verifican
  sus bytes; agregar un soporte incrementa la versión del caso. Un soporte
  sustituido no acredita una nueva decisión. No se copian sus títulos privados
  ni sus motivos al registro general de auditoría.
- `PurchaseClaimDecisionService` implementa decisiones privadas e idempotentes
  de acreditación y revocación. `PurchaseClaimLedger` verifica la cadena global
  del tenant, sus propietarios y su proyección activa. Hay una sola reserva
  activa por compra nativa, aunque existan varios libros.
- Cada decisión conserva el caso y las referencias de soporte que utilizó.
  La recuperación de un recibo confirmado y la revocación usan esa evidencia
  histórica; no requieren que la compra o el archivo sigan disponibles hoy.
  La revocación sí exige autoridad actual, versión y MFA vigente.
- El historial reserva capacidad para una revocación posterior. Las decisiones
  son inmutables en SQL; los cambios de proyección incrementan su versión.
- Las acreditaciones nuevas guardan, dentro de la misma transacción, la
  revisión exacta de la cabecera de SAB cuando coincide con la imagen que
  conserva el diario. Se comprueba la época y su vínculo, incluso si la
  publicación está pendiente. El historial privado muestra solo el número
  de revisión o el estado de verificación.
- La observación de una cabecera sin revisión queda registrada por separado.
  Las decisiones antiguas conservan sus recibos. La revocación preserva su
  vínculo con la acreditación original y sigue disponible cuando desaparece
  el origen. El diario de partidas, pagos y hechos anteriores necesita su
  propia evidencia de atribución.
- `PurchaseClaimTransferCheck` comprueba documentos, asientos y reversos,
  auxiliares y los dos extremos de las asociaciones de pagos de otros libros.
  La falta de un pago nativo no libera una asociación conservada. Un antecedente
  incoherente impide continuar sin revelar los datos del otro libro.

## Referencias capturadas en el origen

El perfil V3 añade un contexto privado a los cambios en cabeceras, partidas,
suministros y pagos de compras. Cada imagen conserva la referencia de la
decisión observada para su documento padre. Al trasladar una fila se consulta
cada padre por separado. Al eliminar físicamente la compra o cambiar su
identidad se retira la referencia para esa generación. La revocación también
retira la referencia, incluso cuando la compra ya desapareció.

La captura guarda solo identificadores técnicos, revisión y huella de la
decisión. El expediente, su soporte y quién lo revisó siguen en el historial
privado. Los eventos previos a esta cobertura conservan su formato y su
alcance. Una época activa V1 o V2 mantiene su contrato.

`accounting:native-changes verify-purchase-reviews --hostname=<tenant>
--epoch=<uuid>` coteja el prefijo publicado con las decisiones congeladas y
devuelve conteos y huellas. El contexto es evidencia de la referencia observada
por el disparador. La vigencia del soporte y el efecto contable se evalúan en
sus propios flujos. Las imágenes sin referencia quedan sin atribuir. Los
movimientos globales de caja y banco requieren su propio contrato.

En **Documentos y comprobantes → Antecedente del documento** se pueden
consultar las cabeceras publicadas que corresponden a la acreditación de la
revisión recibida. El permiso de auditoría y el vínculo vigente del libro
delimitan la consulta. Se conserva el antecedente propio tras revocar y cada
revisión recibida tiene su propio recorrido.

Para mostrar una imagen anterior, el servidor comprueba que coincide con la
cabecera acreditada o que continúa la imagen publicada previa de esa misma
decisión. La consulta pagina por referencia indexada de la acreditación,
verifica cada copia seleccionada y devuelve la huella de los datos mostrados.
Los cambios publicados en partidas y pagos se verifican en el registro privado
del servidor.

## Integración con los movimientos del libro

La revisión de efectos previos depende de la reserva compartida de la compra.
El módulo toma esa reserva en las operaciones indicadas abajo. La acreditación
vigente autoriza el acceso a la compra actual y habilita su recepción.

El libro se bloquea antes de adquirir las reservas de compras en orden
numérico. Después se bloquean los documentos y recursos pertinentes. Los IDs
obtenidos antes de bloquear son pistas de búsqueda. Se releen bajo bloqueo y
no sirven como prueba de propiedad. Una apertura o liquidación con varias
compras adquiere sus reservas antes de bloquear los documentos.

| Camino | Comprobación de vigencia |
| --- | --- |
| Recepción y recepción repetida | Comprueba la acreditación actual. Sella una referencia a la decisión que conserva el libro, sin publicar el caso ni el soporte. |
| Validación y propuesta | Compara la observación recibida y la acreditación actual incluso al devolver una propuesta existente. |
| Envío, aprobación y contabilización | Vuelve a comprobar bajo los bloqueos del efecto definitivo. Los recibos ya confirmados conservan su evidencia. |
| Resolución de cambios del origen | Compara la acreditación y la observación pendiente. El reconocimiento de metadatos requiere la misma decisión para los efectos previos. |
| Aperturas con antecedentes nativos | Comprueba los antecedentes al preparar, validar o vincular partidas. |
| Asociación de pagos | Verifica la acreditación heredada de la compra. Relee la compra padre bajo bloqueo antes de guardar la asociación. |

Los reversos, la regularización de obligaciones propias ya registradas y la
desvinculación de asociaciones históricas deben seguir disponibles sin exigir
una acreditación actual de la fuente. De otro modo no sería posible corregir
los efectos que impiden una transferencia. Una compra manual no se convierte
en origen nativo por tener el mismo tipo documental.

## Lecturas y conciliación

La preparación privada permite revisar compras sin acreditación. Para el
listado ordinario, el servidor selecciona candidatos por decisión activa del
libro y comprueba cada acreditación antes de contar y paginar. Una decisión
puede perder vigencia por cambios de partidas, soportes, identidad o vínculo.

La consulta comprueba pertenencia dentro de una lectura consistente. El
alcance ordinario se limita a 5.000 candidatos y permite acotar el listado
por fechas. Los errores de integridad no se convierten en resultados vacíos.
La consulta directa de una compra ajena o sin acreditación vigente devuelve
una respuesta genérica.

En una nueva conciliación, una compra sin acreditación actual ni antecedente
propio se omite junto con sus pagos. Si existe un antecedente propio, se
conserva su historia contable y se señala que el estado nativo actual no se
puede acreditar, sin copiar sus nuevos detalles financieros ni contarlos como
importes nativos verificados.

La presencia de una versión o captura antigua no demuestra que la compra
perteneciera al libro: tampoco autoriza leer su estado actual. Los manifiestos
y recibos confirmados se conservan como historia, con su integridad original;
no se reescriben ni se completan con una acreditación posterior. Su política de
lectura histórica debe ser coherente entre pantalla, descarga y recuperación.

## Verificación

Las pruebas deben cubrir dos libros, compras sin reserva, revocación,
transferencia, cambios de partidas y soporte, observaciones intermedias,
esperas concurrentes y MFA vencido. También deben comprobar listado, conteo,
paginación y métricas sin filtraciones; recuperación de recibos históricos;
desvinculación con el pago nativo ausente; y ausencia de efectos nuevos al
fallar la acreditación.

Las fixtures positivas deben usar preparación, soporte analizado y decisión
reales del módulo, en una suite con transacciones raíz propias. Insertar un
evento histórico artificial sirve para probar integridad, pero no sustituye
la aceptación funcional del circuito.

Las pruebas y los archivos de evidencia se ejecutan únicamente en entornos
aislados. El frontend se implementa y compila en esta PC. Usar datos ficticios
para las pruebas habituales y mantener los datos privados en el entorno local
aislado. Esta base no acredita
la aceptación completa de la V1 ni los requisitos todavía pendientes de
integración nativa, respaldo o cumplimiento fiscal.
