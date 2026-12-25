---
name: mantener-arqueo-caja-sab
description: Mantener el arqueo y cierre de caja de SAB en VES y USD. Usar al cambiar turnos, conteo físico, diferencias, cierre manual o importado, API móvil y reportes de cierre.
---

# Arqueo y cierre de caja

## Cierre manual

Mantener el mismo protocolo en listado, cabecera, Restaurante, API tenant y MobileApp. Consultar la [guía de clientes y publicación](../../../docs/arqueo_y_vendedor_sab.md) y el controlador compartido [ClosesCash](../../../app/Http/Controllers/Tenant/ClosesCash.php). Resolver la empresa y el usuario autenticado. Exigir administrador o nivel `cash` con turno propio. Conservar CSRF en web.

1. Obtener `cash_id` y `expected` mediante `GET cash/close/{cash}/preview` sin caché. El GET nunca cierra. En [CashReconciliation.vue](../../../resources/js/components/CashReconciliation.vue) iniciar el conteo vacío y mantenerlo ligado a ese turno.
2. Enviar `POST cash/close/{cash}` con `expected` de la vista previa y `counted` físico. Ambos requieren VES y USD, incluso cero explícito, como texto con punto decimal, hasta 18 enteros y 12 decimales. El contado admite cero y valores positivos. Calcular en servidor contado menos esperado por moneda. Exigir `reason` si alguna diferencia es distinta de cero, con máximo de 500 caracteres. Nunca compensar una moneda con la otra.
3. En [CashLedger](../../../app/Services/Payments/CashLedger.php) bloquear el turno dentro de la transacción tenant, comprobar acceso y recalcular saldos. Si ya cerró, devolver el cierre original y `already_closed`. Advertir al operador y evitar que la captura pase a otra caja. Ante 409 resolver mesas abiertas o actualizar la vista previa y pedir reconfirmación si cambió el saldo. Ante 422 conservar el conteo para corregirlo. Ante 403 o 404 comprobar empresa, permisos y turno.

## Persistencia y reportes

- Conservar `balances_by_currency` como saldo teórico. [CashReconciliation](../../../app/Services/Payments/CashReconciliation.php) expone en `reconciliation` origen, responsable, fecha, hora, motivo, estado y valores por moneda. Mantener los valores registrados al cerrar aunque se reviertan movimientos después. Revisar [vueltos y movimientos por moneda](../migrar-venezuela-moneda/SKILL.md) si cambia el cálculo del esperado.
- Reservar `closeImport` al turno recién creado dentro de la transacción de importación de Restaurante. Impedir que el cliente manual active esa excepción. Distinguir importados e históricos sin conteo y mostrar «Sin arqueo» en ambos. Un conteo explícito de cero sí constituye arqueo.
- Aplicar [permisos del vendedor](../mantener-seguridad-sab/SKILL.md) a consultas y descargas. Comparar listado, PDF, tickets de 58 y 80 mm y XLSX en [CashReport](../../../modules/CashReport). La [migración de arqueo](../../../database/migrations/tenant/2026_12_24_120000_add_cash_reconciliation.php) conserva campos nullable. Revertirla elimina los datos del arqueo.

## Verificación

Ejecutar `node --test tests/js/seller-cash-reconciliation.test.cjs`. Revisar `PaymentClassificationTest`, `ClassifiedCashWorkbookTest` y `SellerWorkspaceTest` con datos aislados. Cubrir cierre cuadrado, diferencias de signos opuestos, saldo cambiado entre GET y POST, reintento, turno ajeno y dos empresas. Comprobar la compatibilidad de clientes móviles y web antes de publicar cambios de rutas.
