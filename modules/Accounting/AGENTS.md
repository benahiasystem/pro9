# Módulo contable de SAB

El usuario exige que esta API forme parte de SAB. No crear otra aplicación
Laravel, servidor de API, tabla de usuarios ni autenticación paralela.

- Namespace: `Modules\Accounting`; rutas: `/api/accounting/v1`.
- Identidad: `App\Models\Tenant\User`, guard existente `auth:api` y Bearer de
  `/api/login`. La verificación de operaciones críticas es adicional al login.
- Persistencia: conexión `tenant` de SAB; tablas propias `accounting_*`.
  Cada libro se delimita por organización y empresa, con claves compuestas.
- Compatibilidad actual: Laravel 10, PHP 8.2 y PostgreSQL 17 de SAB. No actualizar
  las dependencias globales como consecuencia de añadir este módulo.
- Trabajo autorizado en `codex/contabilidad-sab-v1`, dentro del worktree aislado
  de contabilidad, creado desde `develop`. Mantener `develop` libre y no cambiar,
  limpiar ni guardar los cambios ajenos del original.
- Todas las pruebas deben usar bases, red, caché y almacenamiento aislados.
  Los datos reales de SAB se prueban solo en una copia privada y aislada en
  esta PC. Mantener datos privados, claves y credenciales en ese entorno.
- Frontend: TypeScript, Vue, Router, Pinia, Axios, Bulma/SCSS, Workbox,
  versiones estables actuales. Consultar, editar, compilar y verificar Contable
  en esta PC, en `/home/benahia/benahia/pro/contable`. Seguir el `AGENTS.md` de
  ese repositorio.
- La PWA ocupa `/contabilidad/`; su service worker no debe controlar SAB.
- Estilo aprobado: Índigo preciso. Usar datos ficticios en pruebas habituales.
  El modo sin conexión admite consultas autorizadas y borradores. Las
  operaciones definitivas requieren el servidor de SAB.

El prototipo independiente `application/api` de AWS quedó sustituido por esta
decisión explícita del usuario. Sus pruebas no validan este módulo.
