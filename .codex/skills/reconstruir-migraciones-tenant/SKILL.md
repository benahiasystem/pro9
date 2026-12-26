---
name: reconstruir-migraciones-tenant
description: Mantener el esquema inicial consolidado y los datos vigentes de SAB, ordenados, reversibles y verificables en bases temporales. Usar al modificar database/migrations/tenant, columnas, índices, claves foráneas o seeders.
---

# Esquema inicial tenant de SAB

## Precisión exacta — contrato del 16/10/2026

Aplicar [cálculos exactos](../mantener-calculos-exactos-sab/SKILL.md). Para instalaciones nuevas esta instrucción sustituye las precisiones de dos/cuatro/seis decimales y redondeos intermedios descritos anteriormente: operar con fracciones exactas, conservar snapshots y representar hasta 12 posiciones; tasas con ocho exactas. Dos decimales sólo en liquidación/presentación que lo requiera. Precio unitario PDF configurable de 2 a 12, con dos por defecto. No convertir tenants ni recalcular históricos. Consultar el informe de cálculos para el estado real de adopción por consumidor.


## Contrato

- Excepción expresa del 14/10/2026: [envío automático HKA](../../../informes/envio_automatico_hka.md) añade `configurations.auto_send_hka` booleano NOT NULL DEFAULT 1 al consolidado. Para empresas existentes sólo se autoriza preparar el comando aditivo e idempotente `hka:upgrade-auto-send-setting`, con selección explícita y `--dry-run`; no ejecutarlo sobre bases reales por inferencia. No reconstruir tablas ni convertir comprobantes. La excepción no habilita otras conversiones/backfills.

- El consolidado define instalaciones nuevas; este flujo no convierte tenants existentes. No copiar bases reales, reconciliar tablas de migraciones ni crear comandos de conversión o backfills.
- Se retiran los scripts `generate_tenant_migrations.php`, `generate_tenant_seed_data.php`, `validate_tenant_migrations.php` y `validate_tenant_seeders.php`: dependían de una base fuente o de reproducir migraciones históricas. La verificación vigente es `FiscalEmissionSchemaTest` sobre bases temporales creadas desde el consolidado.
- En el consolidado base, mantener una migración por tabla. Crear todas las tablas de ese tramo antes de agregar las claves en `2026_08_17_000999_add_tenant_foreign_keys.php`; su `down()` debe retirarlas en orden inverso.
- Laravel administra `migrations`; no incluirla como tabla de aplicación.
- Cada tabla debe declarar directamente sus columnas, tipos, nullability, defaults, índices, motor, charset, collation y comentarios vigentes. No crear campos retirados para eliminarlos después.
- `transfer_account_payments.currency_type_id` es nullable y referencia `cat_currency_types`: conserva la moneda del destino en traslados nuevos, sin completar datos históricos ni modificar tenants existentes.
- Al consolidar una modificación, capturar primero el esquema producido por la rama en una base temporal y comparar el resultado completo. Toda diferencia debe corresponder a una decisión explícita del cambio.
- Mantener un inventario de columnas junto al DDL. No usar contadores `AUTO_INCREMENT` extraídos de datos de prueba como estado inicial.
- Los parámetros de empresa y facturas incluyen modalidad y ambiente obligatorios según `mantener-modalidad-emision-fiscal-sab`.
- Conservar estructuras vigentes de ecommerce, variaciones, inventario y preferencias aunque su creación haya estado antes en una migración incremental. `items.parent_item_id` tiene índice y FK autorreferenciada con borrado restringido.

## Orden posterior al consolidado

`000999` cierra las claves del tramo base. Conservar a continuación el orden que comprueba [TenantMigrationOrderContractTest](../../../tests/Unit/TenantMigrationOrderContractTest.php) en [migraciones tenant](../../../database/migrations/tenant).

1. `2026_11_19_120000_remove_legacy_nrus.php`
2. `2026_12_04_120000_add_benahiacontable_enabled_to_configurations.php`
3. `2026_12_04_120100_add_issuer_rif_to_sale_notes.php`
4. `2026_12_24_120000_add_cash_reconciliation.php` añade origen, responsable y motivo en `cash` y conteo y diferencia en `cash_currency_balances`. Conservar los históricos sin [arqueo](../mantener-arqueo-caja-sab/SKILL.md).
5. `2026_12_24_130000_create_sale_note_change_lines.php` crea los [desembolsos de vuelto](../migrar-venezuela-moneda/SKILL.md#vuelto-de-notas-de-venta) con claves propias a nota, cobro, método y moneda. Sólo el borrado del cobro aplica cascada.
6. `2026_12_24_140000_add_sales_exchange_rates.php` incorpora configuración, permiso de tasa temporal, historial `sales_exchange_rates` y reservas `sales_rate_claims` con FK restrictiva al historial. Conservar los identificadores únicos de reserva en los documentos afectados según el [contrato de tasas](../migrar-venezuela-moneda/SKILL.md#tasa-de-venta-por-empresa).

Estas excepciones tienen su propio `down()`. Verificar en una base temporal la retirada en orden inverso, incluidas las reservas antes del historial. Evitar duplicar las columnas o claves en las creadoras base. Si cambia la secuencia, actualizar la prueba de orden junto con este contrato. La prueba de orden por sí sola no acredita la instalación ni el rollback.

## Datos iniciales

- `database/seeders/data/tenant_initial_data.php` contiene directamente los catálogos actuales. `venezuela_geopolitical_data.php` contiene la jerarquía venezolana.
- `TenantMigrationDataSeeder` carga ambos archivos, antes de `TenancyMockDataSeeder`. Puede repetirse por identidad; no remapea números de documento, monedas, ubicaciones ni grupos existentes.
- Los estados de ecommerce se definen una sola vez en los datos iniciales: trece estados con sus acciones y categorías. El alta no borra ni vuelve a crear ese catálogo.
- No sembrar el servicio de penalidad vinculado al motivo retirado de nota de débito `13`. Conservar el servicio de envío que utiliza ecommerce.
- No sembrar catálogos retirados ni referencias hacia ellos. Si una tabla tiene filas iniciales, comprobar todas sus claves foráneas después del seeding.
- Los datos `MOCK-` pertenecen exclusivamente a `TenancyMockDataSeeder`; no incorporarlos al catálogo inicial al capturar una instalación de prueba.

## Verificación

1. Usar exclusivamente bases temporales con nombres controlados; eliminarlas tanto en éxito como en error. No operar sobre bases reales.
2. Ejecutar `FiscalEmissionSchemaTest` con `SAB_POSTGRES_TESTS=1` dentro del contenedor PHP. Comprueba creación completa, `TenancyDatabaseSeeder`, integridad referencial global, rollback y segunda creación con esquema y datos iguales, normalizando sólo timestamps generados.
3. Mantener `TenantMigrationDataSeederTest`, pruebas de catálogos y de módulos consumidores alineadas con el estado final, sin exigir nombres de migraciones incrementales eliminadas.
4. Probar las operaciones actuales de los módulos afectados en una instalación temporal. Un esquema correcto no sustituye una prueba de creación, búsqueda o cálculo.
5. Validar sintaxis PHP y `git diff --check`. Registrar conteos y diferencias intencionales en el informe del cambio.

## Entrega

Documentar las tablas y datos que cambiaron, elementos retirados, funciones conservadas, resultados de pruebas y limitaciones. No afirmar que se verificaron tenants reales. No crear commits ni desplegar sin la instrucción correspondiente.

## Configuración inicial de pedidos

- Retirar `configurations.has_advanced_statuses` del DDL consolidado y del alta en `ClientController`: no tiene consumidores vigentes y sólo distinguía versiones anteriores del catálogo de estados. Los trece estados actuales se inicializan directamente; no añadir una bandera de conversión completada.
- `FiscalEmissionSchemaTest` verifica la ausencia de esa columna junto a la instalación, seeding, integridad, rollback y repetición.

## Columnas fiscales peruanas retiradas

- La creación inicial no incluye `companies.operation_amazonia`, `configurations.legend_footer`, `configurations.legend_forest_to_xml`, `configurations.default_document_type_03`, `configurations.name_product_pdf_to_xml` ni `document_items.name_product_xml`.
- `format_templates` no siembra `legend_amazonia`. Mantener los identificadores de los demás formatos; no renumerarlos para cubrir el hueco.
- Verificar estas ausencias en `FiscalEmissionSchemaTest`, además de buscar consumidores en PHP, Vue y plantillas antes de retirar una columna.

## Transporte fiscal e históricos retirados

- `documents` no crea `hash`, `qr`, `has_xml`, `has_cdr`, `send_server`, estados de envío/consulta, banderas de éxito ni campos de regularización.
- `dispatches` no crea `sunat_error_response`, `has_xml`, `has_cdr`, `ticket` ni `reception_date`. Conserva `hash` y `qr_url` porque identifican y enlazan la orden de entrega vigente.
- `perceptions`, `retentions` y `purchase_settlements` no crean `hash`, `has_xml` ni `has_cdr`; `voided` no crea `ticket`, `has_ticket` ni `has_cdr`.
- `configurations` no crea `send_auto`, `sunat_alternate_server`, `auto_send_dispatchs_to_sunat` ni `send_data_to_other_server`. No crear tablas `pse_providers`, `migration_configurations` ni `sale_note_migrations`.
- `companies` no crea credenciales SIRE (`sire_client_id`, `sire_client_secret`, `sire_username`, `sire_password`) y el módulo `Sire` no forma parte de la instalación.
- Los niveles centrales/tenant no incluyen `document_not_sent` ni `regularize_shipping`. `FiscalEmissionSchemaTest` debe verificar columnas y niveles ausentes además de la igualdad de los dos ciclos limpios.
- La política de instalación nueva también alcanza las migraciones del sistema relacionadas: `massive_invoices` se define completa en su migración creadora, conserva el módulo y usa `estado_emision`/`mensaje_emision`, sin migraciones incrementales ni columnas SUNAT/XML/CDR.

## Series y correlativos recuperados

- El esquema inicial vigente utiliza `series`, `series_configurations` y `series_device_groups`. Se retiraron las tablas y relaciones exclusivas del módulo de secuencias, perfiles, reservas fiscales y asignaciones anticipadas HKA. No generar una conversión ni modificar tenants existentes para reproducir esta retirada.
- `documents.control_number` y `dispatches.control_number` son texto nullable independiente de serie/número. Las claves únicas documentales incluyen sucursal, ambiente, tipo, serie y número (en notas de venta, sin tipo). `series.number` es NOT NULL DEFAULT ''; su índice único incluye sucursal/tipo/código. Los códigos con contenido mantienen unicidad empresarial por tipo mediante bloqueo y validación de aplicación. Una serie vacía por sucursal/tipo, sin distinguir modalidad. Guías y transferencias tienen `establishment_id` persistido, índice y FK a sucursales.
- `retentions.series`, `perceptions.series` y `purchase_settlements.series` son `varchar(20)` en el esquema inicial para admitir los códigos libres de hasta 20 caracteres. No crear conversiones de bases reales.
- `FiscalEmissionSchemaTest` verifica ausencia de estructuras retiradas, instalación/seeding/rollback/repetición y persistencia comercial. Ver [series y correlativos](../mantener-numeracion-fiscal-venezuela-sab/SKILL.md).

## Persistencia fiscal de facturas y cobros

Al tocar documentos, pagos o relaciones fiscales, aplicar [persistencia fiscal y cobros](../mantener-persistencia-fiscal-venezuela-sab/SKILL.md). Consultar su [informe de implementación](../../../informes/persistencia_fiscal_venezuela_hka.md) para el inventario detallado.

- La cabecera conserva `issuer` obligatorio y fuente/fecha de tasa; las líneas conservan snapshot `iva_rate`. Las creaciones de pagos incluyen moneda propia, principal recibido/aplicado, tasa/fuente/fecha, clasificación IGTF, UUID, snapshot del medio, recibo derivado y reversión.
- Mantener las seis tablas `document_taxes`, `document_currency_totals`, `document_received_retentions`, `document_guarantee_funds`, `document_fiscal_data` y `document_emissions` en sus migraciones `000330`–`000335`, con FKs en `000999`. No desplazar las claves a migraciones incrementales.
- Conservar unicidad de operación de pago, vínculo de cargo IGTF al pago, recibo derivado, comprobante recibido por documento/tipo/agente/número y relaciones documentales únicas. Las restricciones respaldan los bloqueos del servicio ante concurrencia; no reemplazarlas por una validación previa sin índice.
- En el consolidado nuevo, importes, bases, porcentajes y cantidades de negocio usan `DECIMAL(30,12)` y `calculation_snapshot` JSON; tasas `DECIMAL(18,8)`. No actualizar bases existentes. Validar precisión y rango en la aplicación antes de escribir, sin redondeo silencioso de PostgreSQL.
- `companies.igtf_enabled` inicia deshabilitado y `igtf_rate` nullable; conservar auditoría de cambios operativos en `fiscal_configuration_audits`. No sembrar una tasa habilitada desde el catálogo HKA.
- `documents` no crea `ubl_version`, `perception`, `total_unaffected`, `total_free`, `total_igv_free`, `retention` ni `user_rel_subscription_plan_id`. Conservar `user_rel_suscription_plan_id` para suscripciones. `cod_digemid` se retira del JSON de artículo en sus productores; no es una columna adicional que recrear. Mantener `total_exportation` e `invoices.operation_type_id`; las exportaciones de bienes web digital DEMO usan EXP/0201–0203 y snapshots. Añadir en el DDL inicial persons.external_identity_type y su índice de identidad extranjera, y document_currency_totals.exportation, sin migración de tenants existentes. Ver [contrato de exportación](../../../informes/facturas_exportacion_hka.md).
- Los estados de emisión admiten `not_requested`, `prepared`, `pending`, `confirmed`, `rejected`, `uncertain`, `cancelled`. Envío/conciliación DEMO implementan la máquina de estados de la habilidad de emisión; preparación no acredita envío ni aceptación. Cancelación remota continúa sin implementar.
- Verificar precisiones, FKs/índices, instalación/rollback/repetición y persistencia/concurrencia con `FiscalEmissionSchemaTest` en PostgreSQL temporal. Comprobar además que la eliminación de documentos demo limpia las relaciones nuevas con las pruebas de eliminación vigentes.

## Precisión de tasas BCV — instrucción de 7 de octubre de 2026

- SAB conserva tasas como cadenas decimales de ocho posiciones en `DECIMAL(18,8)`, incluidos ceros finales. La API BCV devuelve cadenas y mantiene token fijo.
- Calcular conversiones con `Brick\Math\BigRational` en PHP y `ExactAmount`/`BigInt` en JavaScript. Conservar la fracción durante toda la operación y al recuperarla de la base. HALF_UP sólo para representaciones finales autorizadas, presentación o liquidación; nunca reutilizar esas representaciones para calcular.
- Excepción autorizada para tenants existentes: `exchange-rates:upgrade-precision --all-tenants --dry-run` y luego sin `--dry-run`, tras pruebas en PostgreSQL temporal. El comando amplía únicamente las columnas inventariadas en `config/exchange_rate_precision.php`; no reconstruye bases ni recupera decimales históricos.

## Titulares de facturas por terceros

El consolidado de persons incluye is_third_party=false, third_party_rif nullable varchar(10) único por tenant y third_party_activity nullable varchar(100). document_fiscal_data incluye third_party_person_id nullable y third_party JSON; agregar la FK a persons con ON DELETE RESTRICT en 000999 y retirarla en orden inverso. No convertir tenants existentes. Ver [implementación](../../../informes/facturas_cuenta_terceros_hka.md) y la prueba PostgreSQL de terceros en FiscalEmissionSchemaTest, además de instalación/seeding/rollback/repetición.

## Esquema inicial de perfiles SPE

Aplicar [perfiles SPE](../mantener-sujetos-pasivos-especiales-sab/SKILL.md). Agregar JSON nullable `fiscal_profile` a creaciones de companies/persons y `fiscal_context` a document_payments/document_received_retentions. La nueva tabla `fiscal_profile_versions` tiene creadora 000336, empresa/persona, fecha de vigencia, JSON, actor/registro e índices entidad-fecha; FKs restrictivas a companies/persons/users en 000999 y down inverso. No confundir esta tabla tributaria con los perfiles de numeración retirados.

No sembrar SPE, notificaciones, facultades o perfiles ficticios como datos iniciales reales, ni añadir conversión/backfill. La evidencia SPE inicial del 12/10/2026 tenía 340 tablas/341 archivos; IVA recibido añadió dos creadoras y el inventario pasó a 342/343. Actualizar conteos de prueba sólo por cambios intencionales. Verificar `TenantMigrationDataSeederTest` y creación/seeding/FKs/rollback/repetición de `FiscalEmissionSchemaTest` en bases propias temporales.

## IVA recibido, operaciones y adjuntos temporales

Aplicar [el contrato IVA recibido](../mantener-retenciones-iva-recibidas-sab/SKILL.md) y [su esquema](../mantener-retenciones-iva-recibidas-sab/references/contratos.md#esquema-inicial-y-soporte). Modificar únicamente consolidado de instalaciones nuevas, sin conversiones de tenants anteriores.

- `000332`: estado de aplicación, UUID/hash/solicitud privada, base imponible separada, diagnóstico y reversión auditada. Índice generado nullable único para un IVA pendiente/aplicado por factura; número de comprobante único sólo activo, preservando reemplazos históricos.
- `000334`: `iva_retention_prevision` JSON nullable fuera de pagos/aplicaciones.
- `000337`: `document_iva_retention_operations`, UUID único, acción apply/remove única por comprobante, payload/contexto congelados, reclamo, contadores y recuperación.
- `000338`: `received_retention_uploads`, token único, usuario/vencimiento/ruta/documento consumidor. `000999` agrega FKs restrictivas de operaciones/uploads y `reversed_by`; retirarlas antes de revertir tablas.
- Mantener las precisiones del contrato de cálculos exactos y la limpieza demo en orden dependiente: operaciones/uploads antes de retenciones/documentos. Verificar índices generados, FKs, rollback/repetición y `test_iva_*` en PostgreSQL temporal; el servicio no sustituye restricciones de base.

## ISLR recibido

Aplicar [contrato ISLR](../mantener-retenciones-islr-recibidas-sab/SKILL.md): 000332 añade índice generado único nullable ISLR activo, 000334 previsión JSON separada, 000339 outbox ISLR con resultado privado saneado y FKs factura/comprobante/actor en000999 con retirada inversa. Conservar tabla/outbox IVA y uploads. Inventario actual 343 tablas de aplicación/344 archivos tenant; no convertir instalaciones existentes. Pruebas de coexistencia, idempotencia/concurrencia y rollback/repetición en PostgreSQL temporal.

## Trazabilidad de notas (13/10/2026)

El inventario histórico del 13/10/2026 registraba 346 tablas de aplicación y 347 migraciones tenant. 000318 incorpora partida original restrictiva e inventory_quantity;000323 incorpora UUID/hash/snapshot y unicidad documental;000340 crea devoluciones y000341 ajustes relacionados;000342 crea dispatch_emissions. Dispatches incorpora creation_key UUID nullable único, creation_hash y hka_data JSON. Claves de emisión/orden/ambiente en000999, con retirada inversa. Importes y cantidades DECIMAL(30,12), fracciones en calculation_snapshot y tasas DECIMAL(18,8); claves UUID únicas y FKs factura/nota/cobro/actor/ajuste en000999, con retirada inversa. Se extiende el consolidado para instalaciones nuevas: sin backfill, conversión ni reconstrucción de tenants reales. BBC recibió únicamente la ampliación aditiva expresamente autorizada para pruebas de [órdenes de entrega](../mantener-ordenes-entrega-sab/SKILL.md), sin reset. Verificar creación, semillas, índices, FKs, rollback y repetición en PostgreSQL temporal junto con `TenantMigrationDataSeederTest` y [contrato de notas](../emitir-facturas-notas-hka/SKILL.md).


## Clasificación inicial de cobros — 26/10/2026

Los métodos bancarios incluyen una cuenta fija y comisiones opcionales en el consolidado. `payment_commissions` conserva una sola comisión por movimiento de ingreso mediante clave única y FK restrictiva; sus movimientos derivados figuran en `global_payments`. Declarar las tres claves nuevas en `000999`, con rollback inverso. Las filas bancarias iniciales quedan inactivas hasta asociar una cuenta; no crear cuentas ficticias ni actualizar tenants existentes. El consolidado incorpora una tabla y una migración creadora adicionales.

La instrucción vigente del usuario limita [clasificación y caja por moneda](../../../informes/clasificacion_medios_pago_caja.md) exclusivamente a instalaciones nuevas. Definir la naturaleza del medio, contexto y vínculo de turno en movimientos, moneda de aperturas y `cash_currency_balances` directamente en las creaciones consolidadas y semillas. No preparar comandos de actualización, activaciones por tenant, copias de catálogo previo ni lectores de cajas anteriores para este cambio. Las instalaciones actuales se sustituirán por nuevas; su eliminación y recreación no forman parte de esta implementación. La caja se crea con el cálculo VES/USD disponible desde la instalación.

## Cobros con moneda propia — implementación en curso

Las creadoras de `sale_note_payments`, `income_payments`, `quotation_payments`, `contract_payments`, `technical_service_payments` y `hotel_rent_item_payments` incluyen moneda recibida, importe original, tasa, fuente, fecha y snapshot del método. Las columnas son nullable durante la integración de productores; la migración final declara las claves de moneda y las retira en su `down()`. Hotel agrega una FK única al cobro de la nota de venta y una clave de operación única con hash en `hotel_rent_orders` para reintentos. `FiscalEmissionSchemaTest` comprueba los campos y claves durante instalación, integridad, rollback y repetición. No convertir tenants existentes ni afirmar que todos los canales están integrados hasta verificar sus productores y lectores.

La bandeja móvil `received_payments` requiere `currency_type_id` con FK restrictiva al catálogo de monedas; el productor debe enviar la moneda junto con el importe capturado. No asignar una moneda supuesta a registros históricos ni preparar conversiones de tenants existentes.

## Datos de tarjeta comerciales retirados

- El esquema inicial tenant no crea el catálogo de marcas ni las columnas `has_card` y `card_brand_id` de pagos comerciales; `account_payments` conserva los datos vinculados al registro de suscripciones del sistema. Sin migración incremental.
