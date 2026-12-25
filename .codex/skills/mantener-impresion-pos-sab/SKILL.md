---
name: mantener-impresion-pos-sab
description: Mantener la impresión de tickets de facturas y notas de venta en SAB y POS. Usar al cambiar QZ Tray, selección de impresora, firma de trabajos, PDF de 58 mm o la cola térmica Roccia58.
---

# Impresión de tickets del POS

## Cliente y selección

- Revisar [benahiaPrinter](../../../resources/js/mixins/benahiaPrinter.js), [opciones del comprobante](../../../resources/js/views/tenant/documents/partials/options.vue) y [qzTrayPrinting](../../../resources/js/utils/qzTrayPrinting.js). Conservar la preferencia local `sab.ticket-printer`, con proveedor `buho` por defecto. Para `qz` exigir impresora y cargar `qz-tray` bajo demanda al listar o imprimir. Compartir la conexión en curso y liberar la promesa al terminar. El inicio del POS debe funcionar sin QZ instalado.
- Respetar la selección del ticket HKA cuando corresponda. Para QZ exigir URL del mismo origen y respuesta `application/pdf`. En rutas locales de factura o nota terminadas en `/ticket` pedir `/ticket_58`. Mantener el PDF en base64. Si QZ no confirma en 30 segundos, indicar que se revise la cola antes de reintentar. Evitar duplicados por reenvío automático.
- Para `Roccia58-PDF` y `Roccia58` usar la cola `Roccia58`, densidad 203 dpi, PDF raw ESC/POS con `gs_v_0` y ancho 384 puntos. Añadir una sola vez el avance fijo de 9 mm (`G0pI`). Para las demás impresoras enviar PDF `pixel`, densidad 0, sin avance.

## Firma en servidor

Aplicar [seguridad tenant](../mantener-seguridad-sab/SKILL.md) en [CertificateQzTrayController](../../../app/Http/Controllers/Tenant/CertificateQzTrayController.php). Reservar la administración del certificado al administrador. Mantener la clave privada en el disco tenant y verificar correspondencia y vigencia. El navegador obtiene el certificado público en `GET /certificates-qztray/digital`. Evitar scripts globales y firmantes públicos.

- Para `POST /certificates-qztray/sign` mantener autenticación tenant y `throttle:60,1`. Validar el mensaje JSON canónico con `call`, `params` objeto y `timestamp` entero en milisegundos dentro de ±60 segundos. Límite de 8 388 608 caracteres. Firmar y enviar a QZ los mismos parámetros y tiempo. Conservar SHA512 y respuesta sin caché.
- Admitir únicamente `printers.find` con objeto vacío o `print` con impresora válida, opciones permitidas, una copia y un PDF base64 válido con cabecera `%PDF-`. El único comando adicional permitido es el avance fijo del perfil Roccia58 de 384 puntos. Mantener compatibilidad de firma con PDF raw ESC/POS heredado de ancho omitido o 320 sin avance. Rechazar campos extra y comandos arbitrarios.

## Verificación

Ejecutar `node --test tests/js/qz-ticket-printing.test.cjs` con PHP y dependencias de Composer. Revisar `ExactJsonBoundaryTest` y `CurrentPdfRenderingTest`. Comprobar carga sin QZ, rechazo de mensajes alterados y salida de ambos perfiles. Distinguir simulación, renderizado PDF y prueba física de ancho, corte y avance. Para cambios en Vue seguir [frontend-build](../frontend-build/SKILL.md).
