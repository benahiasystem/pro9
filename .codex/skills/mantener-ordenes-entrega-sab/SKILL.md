---
name: mantener-ordenes-entrega-sab
description: Mantener en SAB el módulo y la presentación de Órdenes de entrega, antes denominado Guía de Remisión, preservando rutas, tablas, códigos y contratos internos de dispatch. Usar al tocar despachos, transportistas, reportes, PDF, correos, catálogos o conversiones a comprobantes.
---

# Mantener Órdenes de entrega en SAB

## Contrato de presentación

- Mostrar `Orden de entrega` en singular y `Órdenes de entrega` en plural.
- Aplicar la denominación a menús, títulos, botones, formularios, mensajes, correos, reportes, exportaciones y PDF.
- El módulo vigente utiliza el código `09`; no ofrecer documentos retirados del transportista.
- No presentar al usuario las denominaciones históricas `Guía de Remisión`, `G.R. Remitente` o `G.R. Transportista`.
- Aplicar [numeración fiscal](../mantener-numeracion-fiscal-venezuela-sab/SKILL.md) a encabezados y referencias: mínimo ocho dígitos, serie con sus guiones cuando exista y campo vacío cuando falte. Usar los helpers compartidos en listado, PDF, correo y reportes; no presentar `Sin serie`, marcadores técnicos ni IDs internos. Los nombres públicos de descarga y adjuntos siguen [distribución documental](../distribuir-documentos-hka/SKILL.md#nombres-visibles-de-archivos), conservando los prefijos propios de la orden.

## Contrato de catálogos y datos

- Sembrar directamente `09 = ORDEN DE ENTREGA`. Los códigos retirados `31`, `71` y `72` no pertenecen al catálogo inicial.
- Mantener `app_modules.dispatches` con la descripción `Orden de entrega` y el permiso técnico `guia` en el catálogo inicial.
- Actualizar semillas y migraciones base, sin renombrar registros de tenants existentes ni ejecutar cambios sobre bases reales.
- No restaurar `2026_09_04_000003_rename_dispatch_module_to_delivery_orders.php`: las altas centrales de módulos y niveles ya contienen las denominaciones actuales y las semillas tenant también. No hace falta un renombrado retrospectivo.

## Compatibilidad técnica

- Preservar nombres internos vigentes como `dispatch` y `dispatches`, sus tablas, claves foráneas, rutas, permisos y campos de API. No restaurar el módulo retirado `dispatch_carrier` ni sus formularios para satisfacer pruebas históricas.
- Preservar el valor técnico del módulo `guia` y el alias de búsqueda `guia` por compatibilidad.
- La orden conserva el registro y PDF comercial local. En Medios digitales DEMO registra intención transaccional en `dispatch_emissions` y emite automáticamente HKA `04` después del commit, con consulta, PDF original A4 y relación con facturas. Producción, anulación remota y correo HKA de órdenes siguen fuera de alcance. No firma XML ni solicita ticket/CDR/SUNAT; no expone `send_sunat`.
- El esquema `dispatches` conserva `hash` y `qr_url` para seguimiento comercial, y elimina `sunat_error_response`, `has_xml`, `has_cdr`, `ticket` y `reception_date`.
- No restaurar `app/CoreFacturalo/WS`, endpoints de consulta CDR ni el selector `auto_send_dispatchs_to_sunat`.
- No confundir las órdenes de entrega con guías documentarias, archivos adjuntos de compra u otros conceptos ajenos al módulo de despachos.

## Persistencia, inventario y HKA DEMO

En el flujo API heredado, un motivo que descuenta existencias bloquea producto y almacén, comprueba el saldo y resta la cantidad exacta aunque el control general de stock esté desactivado. No crear stock inicial a partir de la cantidad de la orden. Mientras la API no transporte una selección completa, rechazar el descuento de artículos con seriales o sin su lote; no inventar trazabilidad. `ExactHttpAcceptanceTest` comprueba saldos de almacén y global, anulación, rollback y una carrera de dos sesiones sobre una unidad. La selección completa de lotes y seriales por API requiere revisión independiente.

Leer [implementación y evidencia](../../../informes/ordenes_entrega_hka.md). Mantener `creation_key` UUID y hash comercial, resolver IDs/snapshots en servidor y usar el almacén de la sucursal de la orden. Repetir una clave no crea otra orden ni otro movimiento. La edición restaura líneas anteriores dentro de la misma transacción y preserva su configuración de descuento de stock. Seriales únicos, enteros y del almacén autorizado; lotes del producto.

`DeliveryOrderInvoiceInventory` conserva cantidades físicas ya trasladadas y lotes/seriales al convertir una o varias órdenes. Productos con trazabilidad requieren una línea por producto con su cantidad completa y unidad original; separar cantidades previamente trasladadas de cantidades nuevas. Bloquear edición fiscal y anulación local de órdenes HKA pendientes, inciertas o confirmadas. Conciliar antes de reenviar una solicitud incierta; conservar UUID, identidad y payload.

La salida de una orden nueva con descuento también registra el stock global y su Kardex exacto; la reversión usa su marca original. Al facturar una orden proveniente de una nota de venta, comprobar el Kardex de esa nota y distribuir su cantidad sólo una vez entre órdenes ya facturadas y nuevas. Rechazar la conversión si no se puede verificar el movimiento global físico o éste difiere del movimiento de almacén; los servicios marcados sin inventario no necesitan Kardex. Las devoluciones de factura restituyen ambos saldos. Verificar las pruebas `test_sale_note_delivery_order_invoice_preserves_single_inventory_movement`, `test_sale_note_fraction_is_allocated_only_once_across_invoiced_orders`, `test_sale_note_service_through_delivery_order_does_not_require_a_stock_movement` y `test_dispatch_invoice_credit_restores_global_and_warehouse_stock`. Los movimientos históricos incompletos y las presentaciones que produzcan saldos distintos no se reconstruyen por inferencia.

Para notas de venta nuevas de productos simples, conservar la cantidad física de la presentación en el Kardex global y revertirla desde su marca original al editar, borrar o anular; la anulación de almacén usa la misma cantidad exacta y es transaccional. No editar o anular una nota con factura u orden de entrega vigente; la persistencia de la orden vuelve a validar la nota bajo bloqueo. Verificar `test_sale_note_presentation_moves_and_restores_exact_physical_inventory` y `test_sale_note_presentation_through_order_invoice_and_partial_credit`. Al convertir directamente notas de venta a factura, `SaleNoteInvoiceInventory` verifica sus movimientos globales y de almacén, descuenta sólo la cantidad adicional, conserva lotes y recupera las fracciones de origen. Verificar las pruebas `test_direct_sale_note_invoice_does_not_repeat_physical_inventory`, `test_direct_sale_note_invoice_keeps_lot_and_partial_return`, `test_related_sale_notes_preserve_grouped_periodic_quantities` y las pruebas de cobros. Los paquetes nuevos congelan su composición y almacén; la edición, anulación, factura y NC usan esos componentes exactos. Agrupar sólo composiciones iguales y no aceptar componentes enviados por el cliente. Verificar `test_sale_note_pack_edit_delete_and_void_use_original_components`, `test_sale_note_pack_invoice_and_credit_keep_original_exact_components`, las pruebas de agrupación y la cadena HTTP. Los paquetes históricos sin composición congelada, con lotes o seriales, fusionados o con modificadores, así como otros movimientos adicionales sin traza, siguen rechazados; ver el informe QA.

La fuente del diálogo de conversión propone la moneda configurada del medio, muestra importe recibido y tasa cuando difiere del comprobante, filtra el destino y utiliza la configuración fiscal compartida antes de guardar. El reparto de pagos usa centavos exactos. Las pruebas `dispatch-invoice-receipts.test.cjs` y `payment-classification.test.cjs` verifican plantilla, validación y destino; requieren compilación y comprobación en navegador para acreditar la experiencia completa.

Al alternar contado y crédito en la conversión, conservar los abonos introducidos y las cuotas editadas. La sugerencia automática de efectivo intacta se retira al pasar a crédito; un abono modificado se conserva. Sugerir cuotas sólo por el saldo tras abonos y omitirlas del envío al contado sin borrar el borrador. Consultar la tasa documental antes de calcular partidas y no admitir una tasa inválida; sumar cantidades y calcular importes con aritmética exacta, conservando la afectación IVA del artículo. Verificar en conjunto `dispatch-invoice-receipts.test.cjs` y la integración PostgreSQL de la orden con cobro USD.

El generador `scripts/prepare_delivery_order_demo.php` se limita a BBC DEMO y tiene manifiesto, bloqueo de ejecución y claves estables. Su ampliación de esquema BBC fue expresamente autorizada para estas pruebas; no extenderla automáticamente a otros tenants. Concurrencia, rollback y cambios de configuración se prueban en bases temporales.

## Verificación obligatoria

1. Buscar variantes visibles de la denominación anterior fuera de las excepciones técnicas.
2. Probar con `DeliveryOrderNamingContractTest` que el catálogo inicial contiene `09 = ORDEN DE ENTREGA`, excluye 31/71/72 y conserva los identificadores técnicos actuales de módulo y permiso.
3. Verificar menú, listado, creación, mensajes, correo, reportes y PDF.
4. Ejecutar las pruebas de contrato relacionadas. Aplicar `frontend-build`; no compilar por iniciativa propia.
5. Si cambia presentación documental, ejecutar `DocumentNumberDisplayTest`, `DocumentFileNameTest` y `tests/js/empty-series-display.test.cjs`; revisar referencias de factura/orden, serie vacía y nombres de PDF y adjuntos, además de las pruebas de autorización afectadas.

## Permisos centrales de instalación nueva

- La migración inicial de niveles `2024_12_16_141507_update_modules_levels_table.php` no inserta ni reasigna `dispatch_carrier`. Se retira `2026_09_04_000004_disable_carrier_dispatches.php`, que únicamente borraba ese permiso después de crearlo.
- Conservar `dispatches`, `dispatchers`, `drivers` y `transports` y sus identificadores originales. No renumerar permisos para llenar el hueco del registro retirado.
- `FiscalEmissionSchemaTest` ejecuta las migraciones centrales en una base temporal y comprueba que existe `dispatches` y no se crean los permisos retirados del transportista.
