# Arqueo de caja e inicio del vendedor en SAB

## Transición de clientes

El listado de caja, el encabezado, restaurante y las API de SAB y MobileApp comparten el mismo cierre. Las rutas son relativas al prefijo de cada aplicación. En restaurante se antepone también `restaurant/`. Se requiere la sesión o credencial del usuario de la empresa. En web se mantiene la protección CSRF.

1. Consultar el turno con `GET cash/close/{cash}/preview`. La respuesta incluye el identificador de la caja y el saldo esperado de cada moneda.

~~~json
{"cash_id":42,"expected":{"VES":"5000","USD":"150"}}
~~~

2. Solicitar el conteo físico sin precargar el saldo esperado. Confirmar con `POST cash/close/42` y encabezados `Content-Type: application/json` y `Accept: application/json`. El GET anterior ya no cierra cajas.

~~~json
{
  "expected": {"VES":"5000","USD":"150"},
  "counted": {"VES":"4900","USD":"152"},
  "reason": "Diferencias en el vuelto del turno"
}
~~~

Enviar importes como texto con punto decimal, sin agrupadores, hasta 18 enteros y 12 decimales. Se exigen VES y USD, incluido el cero explícito. El efectivo contado debe ser no negativo. El servidor calcula contado menos esperado y exige una explicación de hasta 500 caracteres si alguna moneda difiere. En este ejemplo guarda −100 VES y +2 USD. El saldo teórico no se modifica para compensar la diferencia.

3. Consultar `reconciliation` en la respuesta. Incluye estado, origen, responsable, fecha, hora, motivo y `amounts` por moneda con esperado, contado, diferencia y estado. `balances_by_currency` conserva su estructura. Un reintento sobre la misma caja cerrada devuelve `already_closed: true` y el cierre original. Mostrar la advertencia al usuario y no reenviar el conteo a otro turno.

| Respuesta | Acción del cliente |
|---|---|
| 403 o 404 | Comprobar empresa, permiso e identificador del turno. |
| 409 | Actualizar la vista previa y solicitar confirmación si cambió el saldo. Si hay mesas abiertas, atenderlas antes del cierre. |
| 422 | Corregir los campos señalados conservando los importes del usuario. |

Las importaciones automáticas de restaurante cierran su propio turno nuevo dentro de la transacción de importación. No se admite activar esta excepción por parámetro en el cierre manual. Los turnos importados y los históricos sin conteo muestran «Sin arqueo», con origen diferenciado.

## Publicación y comprobación

- Probar la migración aditiva de tenant en una empresa aislada. Conservar la copia de seguridad y aplicar la migración por empresa antes de habilitar el código. Las columnas nuevas admiten nulos.
- Coordinar la actualización de clientes externos y móviles antes del cambio de contrato. Publicar el servidor y los recursos de Vite compatibles juntos. Reiniciar los procesos que conserven código o rutas anteriores.
- Verificar una caja cuadrada y una con diferencias en ambas monedas. Comparar el listado, el PDF, los tickets de 58 y 80 mm y el XLSX. El arqueo muestra los saldos guardados al cierre. El detalle de movimientos puede reflejar reversiones posteriores.
- Crear un vendedor con la selección sugerida. Editar otro con permisos adicionales y aplicar la plantilla dos veces. Comprobar que cancelar no modifica la cuenta, que guardar conserva los permisos adicionales y que las acciones de inicio respetan la selección.
- Abrir caja, vender y consultar notas con dos cuentas. Si Ana registra una venta asignada a Luis, solo Ana debe encontrar esa nota en su listado de vendedor. Repetir con dos empresas en un entorno de prueba.
- Ante un fallo, detener la publicación, conservar las columnas y los arqueos existentes y corregir el cliente o servidor afectado. La reversión del esquema elimina los datos de arqueo.
