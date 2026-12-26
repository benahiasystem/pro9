---
name: frontend-build
description: Controlar la compilación de assets de SAB y la sincronización del compilado y logos de BenahiaPOS. Usar antes de ejecutar `npm run build`, `npm run dev`, `npm run watch`, Vite, Yarn, pnpm u otro comando de compilación, o antes de modificar `public/build/`. También usar cuando cambios en `resources/js`, `resources/sass` o archivos Vue requieran compilación para verse en el navegador.
---

# Controlar la compilación de assets

No ejecutar comandos de build por iniciativa propia: la compilación la ejecuta el usuario.

## Restricciones

- No ejecutar `npm run build`, `npm run dev`, `npm run watch`, `npm run dev-simple`, `vite build`, `npx vite`, `yarn build` ni `pnpm build`.
- No editar archivos generados en `public/build/`, incluidos `assets/*.js`, `assets/*.css` y `manifest.json`.
- No modificar bundles para reflejar cambios de fuentes.

El build tarda aproximadamente dos minutos, cambia hashes en el manifiesto y puede ensuciar el estado de Git con muchos assets. El usuario decide cuándo asumir ese costo, normalmente porque ya tiene un watcher en su terminal.

## Flujo

1. Editar únicamente fuentes en `resources/js/`, `resources/sass/` y los archivos Vue relacionados.
2. Completar y verificar el cambio sin compilar.
3. Informar los archivos modificados e indicar que falta compilar para verlo en el navegador.

Si el usuario solicita explícitamente compilar —por ejemplo, “compila”, “haz el build” o “corre Vite”— ejecutar sólo el comando solicitado.

## Lectura de bundles

Permitir lectura de `public/build/` para diagnóstico, por ejemplo buscar texto en assets o revisar `manifest.json`. La restricción aplica a compilar o editar, no a inspeccionar.

Si el usuario mantiene un watcher externo, comprobar que el manifiesto y los assets cargados por la pestaña correspondan a las fuentes actuales antes de validar visualmente. Recargar cuando estén disponibles y volver a abrir un comprobante existente, evitando generar otra venta sólo para renovar la ventana. La validación de plantilla/script y las pruebas simuladas no acreditan el comportamiento del bundle cargado ni el envío real desde otra entrada del diálogo.

## Cliente BenahiaPOS

- Distinguir `public/benahiapos/` de `public/build/`. El cliente se mantiene en el repositorio BenahiaPOS. Para una actualización solicitada seguir el [procedimiento local](../../../README.md#actualizar-benahiapos-en-sab-local) con Pro9 en `develop` y la versión de Node de `.nvmrc` del cliente. Desde ese repositorio, `npm run build:sab` compila, valida la PWA y sincroniza `dist/`. Para una compilación existente usar `npm run sync:sab`.
- Revisar `git status --short --untracked-files=all -- public/benahiapos/` desde Pro9 antes y después. Comprobar archivos retirados, conflictos y hash de entrada en `/benahiapos/app` sin borrar ventas pendientes. La sincronización local deja los cambios para revisión. Un push a `prod` despliega SAB completo y requiere una solicitud de publicación.
- `php artisan benahiapos:sync` reaplica la marca al compilado presente. [BenahiaPosSyncCommand](../../../app/Console/Commands/BenahiaPosSyncCommand.php) respeta la elección de logo del sistema, personalizado o predeterminado. Si falta el compilado omite la operación. Al retirar una personalización, [BenahiaPosLogoService](../../../app/Services/System/BenahiaPosLogoService.php) debe preferir `images/bpos-logo.svg` y `images/bpos-isotipo.svg` de la versión instalada según `LOGO_FILES`, con respaldo antiguo sólo si falta el recurso. Conservar la revalidación de caché y verificar `SystemConfigurationImageUploadTest::test_bpos_restores_current_brand_after_removing_a_custom_logo`.
