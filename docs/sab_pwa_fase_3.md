# SAB PWA · Fase 3 · Prueba de punto de venta

El 27 de diciembre de 2026 se imprimió **un ticket físico** desde Ubuntu en la impresora USB de esta PC. El usuario confirmó que salió completo, vertical, legible y con espacio para desprenderlo. El controlador de impresión fue CUPS. La integración directa de la PWA con una caja mediante QZ Tray no se ha validado en hardware.

[PDF de ensayo](sab_pwa/ticket-prueba.pdf) · [Trama enviada a la impresora](sab_pwa/ticket-roccia58.png)

La imagen se reconstruyó a partir del trabajo binario para verificar la orientación antes del envío. La comprobación del papel procede de la confirmación del usuario.

## Plan de cinco fases

| Fase | Alcance y estado |
|---|---|
| 1 | [Inventario y acceso por empresa](sab_pwa_fase_1.md). Realizado. |
| 2 | [Piloto en Ubuntu](sab_pwa_fase_2.md). Acceso, Productos y verificación de la web existente. |
| 3 | Impresión, descargas y PDF. Comprobada la salida física por CUPS y la descarga en Chrome en ensayos separados. |
| 4 | [Integración y matriz de cobertura](sab_pwa_fase_4.md). Ver [pruebas locales de navegación](sab_pwa_navegacion_local.md). |
| 5 | Ubuntu con instalación, cierre, bloqueo sin red, actualización y reactivación de la caché comprobados. Pendientes el cambio de empresa autenticada en Windows y el recorrido nativo en ese sistema. |

La aplicación sigue integrada en Pro9. La verificación de la web de la fase 2 no sustituye la migración de la fase 4.

## Evidencia en esta PC

- Rama develop de Pro9, base 6b949fd9e y cambios locales. Sin despliegue, venta, emisión fiscal, escritura en bases reales ni modificación de la configuración de las impresoras.
- CUPS tenía dos colas para la misma POS58. Se esperó a que la detección USB confirmara la conexión. El [generador](../tests/Browser/sab-ticket.php) usa TicketPdf y mPDF con la geometría de 56 mm del formato ticket_58, texto de calibración y la leyenda «SIN VALOR FISCAL».
- El primer procesamiento de la página corta giraba el documento. Se descartó antes de imprimir. La opción de orientación vertical 3 y el ajuste al área imprimible en el formato X48MMY65MM del controlador Roccia58-PDF dieron una trama de 384 puntos a 203 ppp. Se inspeccionó la trama y se envió una única copia ya convertida a Roccia58 en modo raw. El trabajo Roccia58-57 terminó en estado IPP 9, con una impresión completada y cola vacía. No se activaron corte automático ni cajón. La orientación se fijó para el ensayo, sin cambiar los valores predeterminados del sistema.
- Chrome 159.0.8154.112 cargó la interfaz compilada de SAB desde loopback con su service worker. El [ensayo de navegador](../tests/Browser/sab-ticket.cjs) añadió enlaces temporales al DOM para descargar un ticket de calibración y dos consolidados de 58 y 80 mm generados por SAB. Se compararon nombre y bytes de los tres archivos. Se verificó el total de 503,00 de los consolidados. Tras desconectar la red del navegador siguió disponible el acceso y quedaron seis recursos públicos en Cache Storage, sin PDF.
- Las descargas utilizaron un servidor de prueba local y un perfil temporal. No se verificó una descarga autenticada iniciada en una pantalla de venta de la PWA. La aplicación instalada sigue ofreciendo acceso y consulta de Productos. Los archivos que el usuario descargue en un navegador habitual pueden permanecer en Descargas tras cerrar sesión.
- Pasaron 92 pruebas PHP con 3221 aserciones de renderizado, tamaños, plantillas, descargas, precisión JSON y almacenamiento temporal. También pasaron 7 pruebas Node, cuatro de QZ con dobles y tres de PWA. QZ estaba instalado e inactivo. No se firmó ni envió un trabajo real con QZ. Si se elige ese canal en la migración, queda verificar autorización y firma con la sesión de la PWA, entrega desde el POS y control de duplicados. Solo se imprimió en papel de 58 mm.

## Repetición sin gasto de papel

Desde la raíz de Pro9 con dependencias instaladas, la compilación existente en public/sab-pwa, Google Chrome, PHP, Node, Docker con la imagen local de pruebas y pdftotext. La opción --roccia requiere además la cola local Roccia58-PDF y su controlador. Omitirla para comprobar solo navegador, PHP y Node.

```bash
tools=$(mktemp -d)
npm install --prefix "$tools" --ignore-scripts --no-audit --no-fund playwright-core@1.65.0
NODE_PATH="$tools/node_modules" bash tests/Browser/sab-ticket.sh --roccia
```

El [ejecutor](../tests/Browser/sab-ticket.sh) aísla PHP sin red, oculta .env, monta el código en lectura y deja las muestras locales en un directorio temporal indicado en la salida. El filtro convierte a un archivo binario sin ponerlo en cola. No hay reenvío automático ni cambios en public/build, BenahiaPOS o Mozo.
