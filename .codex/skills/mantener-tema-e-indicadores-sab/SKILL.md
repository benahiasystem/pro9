---
name: mantener-tema-e-indicadores-sab
description: Mantener en SAB el acceso y la recuperación de contraseña con tema por empresa, el tema Corporativo de los tenants nuevos, el indicador MODO DEMO de la cabecera y la línea de color junto al número que abre el detalle en los listados comerciales.
---

# Tema e indicadores de SAB

## Tema inicial del tenant

El alta del panel, la API y el autorregistro convergen en `ClientController::storeNewTenant`. El diseño de referencia combina el skin **Default** (`default.css`), la paleta **Corporativo** (`visual.sidebar_theme = corporate`) y la barra lateral clara, compacta y flotante. En el alta, conservar la selección de skin que el administrador haya establecido para los nuevos tenants. La paleta del superadministrador se guarda por separado en `system.configurations.visual.theme_color`. [Controlador de alta](../../../app/Http/Controllers/System/ClientController.php)

La migración del skin actúa sobre `system_skins` en la base central. Cambia el antiguo Black predeterminado cuando cumple las condiciones de la migración y Default está visible. Para verificar el resultado, crear un tenant de prueba y consultar su propia configuración junto con `skins.filename`. [Migración central](../../../database/migrations/2026_12_08_000001_set_standard_tenant_default_skin.php) · [Guía de tenancy](../mantener-tenancy-2-sab/SKILL.md)

## Inicio de sesión y recuperación de contraseña

Usar [TenantLoginView::data](../../../app/Support/TenantLoginView.php) en los controladores de login, solicitud del enlace y restablecimiento. Con `use_login_global` activo, tomar configuración de acceso, logo y fondo del sistema. En modo local usar configuración y logo de la empresa. Conservar la empresa actual, la visibilidad del logo y el fondo predeterminado `#ffffff`.

El skin y `visual.sidebar_theme` siempre pertenecen al tenant. Para `white` seleccionar `light` sólo con `light.css` y `default` en los demás casos. Mantener la pantalla utilizable si falta la paleta en `public/json/themes/themes.json`. Revisar [layout](../../../resources/views/tenant/layouts/auth.blade.php) y [vistas y campos compartidos](../../../resources/views/tenant/auth) en móvil y escritorio. Comprobar ambos modos con dos empresas de temas distintos, errores de validación, visibilidad de contraseña y conservación del token al restablecer.

## Indicador de entorno

En la cabecera de escritorio, el modo demo lleva una línea vertical del color primario, un punto ámbar y el título **MODO DEMO**. La segunda línea muestra «Conectado a» seguido de la modalidad fiscal real. Conservar el enlace a configuración según los permisos y el tratamiento independiente de producción y del modo interno. El marcado está en Blade y los estilos `header-demo-status` en el CSS público de Porto. [Cabecera](../../../resources/views/tenant/layouts/partials/header.blade.php) · [Estilos](../../../public/porto-light/css/custom.css)

## Número que abre el detalle

Reutilizar [DocumentNumber.vue](../../../resources/js/components/DocumentNumber.vue). El componente renderiza un botón nativo, muestra el identificador recibido en el slot y emite `click`. Cada listado pasa su identificador tal como lo recibe, incluidos el prefijo y los ceros iniciales, añade una etiqueta accesible y mantiene `@click="clickDetail(row)"` para abrir el registro de esa fila.

La línea izquierda mide 3 px. El número hereda el color del texto de la fila y conserva el foco visible. La correspondencia entre tipos y colores se mantiene en [document-number.css](../../../resources/sass/components/document-number.css). Para localizar los consumidores actuales, ejecutar `rg -l '<document-number ' resources/js/views modules --glob '*.vue'` desde la raíz del proyecto.

| Listado | Valor de `data-document-type` y color |
| --- | --- |
| Comprobantes y compras | Usar `row.document_type_id`. Factura `01` naranja, crédito `07` celeste, débito `08` azul y nota de entrada `NE76` verde azulado. Los códigos fiscales conservan los colores de la leyenda. |
| Cotizaciones de venta y de compra | `quotation`, azul corporativo |
| Notas de venta | `sale-note`, verde |
| Pedidos | `order`, verde azulado |
| Órdenes de compra | `purchase-order`, índigo |
| Gastos | `expense`, rosa por defecto. Pasar además `row.expense_type_id` en `data-expense-type`. Planilla (1) verde, honorarios (2) violeta y servicio público (3) cian. |
| Contratos | `contract`, violeta |
| Servicio técnico | `technical-service`, cian |

Compras obtiene el código desde `Purchase::getCollectionData()` y gastos desde `ExpenseCollection`. Mantener esos identificadores en la respuesta aunque cambien las descripciones visibles. [Datos de compras](../../../app/Models/Tenant/Purchase.php) · [Datos de gastos](../../../modules/Expense/Http/Resources/ExpenseCollection.php)

## Verificación

- Para cambios Vue o CSS del componente, seguir [frontend-build](../frontend-build/SKILL.md). Cuando se solicite compilar, ejecutar `npm run build` y comprobar que los archivos JS y CSS servidos coincidan con la entrada `resources/js/app.js` del manifiesto de Vite.
- En el tenant, abrir una fila existente. Comprobar el color con el skin activo, el número completo y que tanto el clic como la activación por teclado abran el detalle correspondiente.
- Si un listado está vacío, utilizar filas de prueba con sus identificadores de tipo y el componente compilado. Distinguir esa cobertura de los detalles abiertos con registros reales.
