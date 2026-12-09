# Producción de SAB en Supabase

La aplicación se ejecuta desde imágenes inmutables. PostgreSQL y los archivos de negocio viven en Supabase. Usa siempre `-f docker-compose.production.yml` para seleccionar esta pila y las imágenes por digest de una sola entrega.

## Preparación

1. Prepara un proyecto Supabase de pruebas y uno dedicado a producción con PostgreSQL 17, conexión directa y Storage privado. Configura un bucket privado, activa el endpoint S3 y guarda sus credenciales exclusivamente en el backend. Restringe el acceso a PostgreSQL a las redes de los operadores y los servidores de SAB. Verifica conectividad IPv6 directa o IPv4 dedicado desde los contenedores.
2. Desde una estación autorizada, configura `PGHOST` con el host directo, `PGUSER=postgres`, `PGSSLMODE=verify-full`, `PGSSLROOTCERT` con la CA del proyecto y `PGPASSFILE` con un fichero de modo 0600. Define las tres credenciales SAB y `DB_DATABASE=sab` en el entorno privado. Ejecuta `SAB_MANAGED_BOOTSTRAP=1 bash docker/postgres-init.sh` una vez con destino nuevo. Usa las credenciales administrativas del proyecto solo durante este paso. Si se interrumpe, inspecciona los roles y bases creados antes de reanudar.
3. Prepara los archivos a partir de [compose.env.example](compose.env.example) y [runtime.env.example](runtime.env.example). El secreto inicial de superadministrador se monta solo en el servicio `install`. Redis recibe `REDISCLI_AUTH` en su archivo privado y SAB recibe el mismo valor como `REDIS_PASSWORD`. Utiliza una cadena hexadecimal aleatoria de al menos 32 caracteres. Configura la API BCV con el mismo token en ambos servicios. Configura Centrifugo con `CENTRIFUGO_HTTP_API_KEY`, `CENTRIFUGO_CLIENT_TOKEN_HMAC_SECRET_KEY` y los orígenes HTTPS permitidos. Usa permisos de lectura para el UID del contenedor en cada secreto montado.
4. Construye los objetivos `release-php` y `release-nginx` de `docker/php.Dockerfile` desde el mismo commit. Publica las imágenes candidatas en el registro de la instalación y anota sus digests. Instala un certificado de Cloudflare Origin CA o de una CA pública que cubra el dominio raíz y el wildcard de empresas. Define `SAB_ORIGIN_CERT_FILE` y `SAB_ORIGIN_KEY_FILE` con sus rutas en el servidor. Usa en `SAB_ORIGIN_BIND_IP` la IPv4 privada de la interfaz EC2 que recibe NAT desde la IPv4 pública. Limita TCP 443 en AWS a los [rangos IPv4 oficiales de Cloudflare](https://www.cloudflare.com/ips-v4). Usa esas mismas redes en el archivo `SAB_CLOUDFLARE_REAL_IP_FILE`, una línea `set_real_ip_from CIDR;` por red. Mantén ambas listas sincronizadas. No publiques HTTP ni los puertos internos.
5. Valida la configuración con `docker compose --env-file /etc/sab/compose.env -f docker-compose.production.yml config --quiet`. Usa los mismos argumentos para `up -d redis`, `run --rm install` y `up -d php nginx worker storage-worker scheduler api-bcv centrifugo`. Ejecuta `exec php php artisan sab:check-production` y verifica `/healthz`, inicio de sesión, alta de dos empresas, archivos privados, documentos, BCV y ambas colas. Tras aprobar el candidato, apunta los registros con proxy de Cloudflare a la IPv4 pública de EC2, selecciona TLS Full (strict), redirige HTTP a HTTPS en Cloudflare y evita la caché de rutas de aplicación. Comprueba el certificado del dominio raíz y de los subdominios y la conexión WebSocket segura antes de abrir tráfico. Mantén alertas para fallos HTTP, colas, scheduler, BCV, cuota de Storage y antigüedad del último respaldo.

Para una instalación que usaba un túnel, detén únicamente el conector de SAB y verifica que Nginx pueda usar TCP 443 antes de cambiar DNS. Si la IPv4 pública de EC2 es dinámica, comprueba el registro A después de detener y volver a iniciar la instancia.

## Respaldo y recuperación

En una ventana de mantenimiento, detén los productores de escrituras y drena las colas. Ejecuta `run --name sab-db-backup maintenance sh -ec 'php artisan down && php artisan bk:bd todos --quiesced'` para crear el paquete de bases. Copia la ruta indicada a un destino privado con `docker cp` antes de retirar el contenedor. Mantén el archivo del rol de migración reservado para los servicios install y maintenance. Para archivos, usa `bk:files todos`, deja ejecutar el worker administrativo durante el respaldo y guarda una copia cifrada del ZIP publicado en el bucket. Conserva `APP_KEY` y `TENANCY_KEY` por separado. Mantén la aplicación sin tráfico de escritura durante ambos respaldos.

Ensaya la recuperación con otro proyecto, otro bucket vacío y las claves originales. Restaura la central y los tenants con `sab:restore-central` y `sab:restore-tenant` desde el paquete de bases. Extrae el ZIP individual de cada empresa del respaldo de archivos. Ejecuta `sab:restore-storage UUID RUTA` para cotejar el catálogo y luego repite con `--apply` y `SAB_STORAGE_RECOVERY=true` en el entorno de recuperación. Usa el ámbito `_system` con el ZIP global para los recursos gráficos compartidos. Comprueba autorización, documentos y adjuntos de dos empresas antes de habilitar tráfico. Conserva el candidato anterior y su compatibilidad con el esquema. Si el candidato nuevo recibió escrituras, preserva primero esas escrituras y objetos antes de cambiar de revisión.

Para una revisión manual del candidato, ejecuta `composer audit --locked --no-dev` dentro de su imagen PHP. La batería completa de PostgreSQL se ejecuta aparte con `php scripts/test_postgresql.php`. El arranque conserva Laravel 10 y Vue 2. Mantén las integraciones deshabilitadas hasta acreditar su aceptación.

## Despliegue automático desde prod

El workflow `production.yml` construye ambas imágenes de cada revisión de `prod` y publica
`php-<SHA>` y `nginx-<SHA>` en el único repositorio privado `sab` de Docker Hub Personal.
Compose usa los digests del manifiesto. Conserva las imágenes y el paquete de la revisión activa,
de las revisiones candidatas pendientes y de la última revisión sana anterior.

### Habilitación inicial

1. Crea el repositorio privado en Docker Hub y dos tokens personales. Guarda el token de escritura
   como parámetro estándar `SecureString` en `/sab/production/dockerhub-push` y el token de
   solo lectura en `/etc/sab/dockerhub-pull.token`, con propietario root y modo 0600.
   Conserva el entorno de Laravel en `/etc/sab/runtime.env`, las credenciales de migración
   en `/etc/sab/db-admin.env` y los demás archivos privados en el servidor.
2. Crea un bucket S3 privado en la región de EC2, con bloqueo de acceso público. Configura el
   proveedor OIDC de GitHub y el rol de entrega con audiencia `sts.amazonaws.com` y el
   sujeto exacto de `benahiasystem/pro9` para `refs/heads/prod`. Concede al rol lectura del
   parámetro de publicación, escritura de objetos en el prefijo `releases/`,
   `ssm:SendCommand` solo para la instancia y el documento `SAB-DeployProduction`, y
   `ssm:GetCommandInvocation` para consultar el resultado. La instancia necesita su perfil de
   SSM, lectura del prefijo `releases/` y salida HTTPS hacia Docker Hub.
3. En EC2 instala Docker Compose v2, AWS CLI, jq, curl y flock. Instala `sab-deploy.sh` como
   `/usr/local/sbin/sab-deploy`, propietario root y modo 0755. Copia `deploy.env.example`
   a `/etc/sab/deploy.env`, llena sus valores y aplica modo 0600. Usa en `SAB_COMPOSE_ENV_FILE` el archivo
   privado de interpolación que emplea la pila activa. En EC2 con origen directo
   es `/etc/sab/direct-compose.env`. Configura solo las capas aplicadas a la pila activa. Registra `deploy-ssm.yml`
   como el documento de comando `SAB-DeployProduction` y comprueba que el agente soporte
   la interpolación `ENV_VAR` (SSM Agent 3.3.2746.0 o superior).
4. Registra la línea base conservando el Compose y las imágenes exactas que ya están
   atendiendo tráfico. Como root, crea
   `/var/lib/sab-deploy/releases/<SHA_ACTIVO>/0-0/` con `compose.yml`,
   `docker/centrifugo/config.json` y `manifest.json`. El manifiesto contiene `sha`,
   `php` y `nginx` (referencias completas por digest), `compose` y `centrifugo`
   (SHA-256 de ambos archivos), y `schema` (salida de `schema-fingerprint.sh`
   en un checkout limpio de la revisión cuyo esquema está aplicado). Verifica que las
   imágenes del punto de retorno estén disponibles localmente y ejecuta las comprobaciones
   de producción. Guarda `<SHA_ACTIVO>/0-0` en `/var/lib/sab-deploy/active` y
   la huella en `/var/lib/sab-deploy/schema`. Mantén el directorio privado de root.
   Para la línea base de EC2 con imágenes locales `sab-php:<SHA_CORTO>` y
   `sab-nginx:<SHA_CORTO>`, registra esas etiquetas (nueve caracteres) en `php` y
   `nginx`, y el ID SHA-256 exacto de cada imagen local en `php_id` y `nginx_id`.
   Conserva ambas imágenes locales y las capas de red e infraestructura de `/etc/sab`.
   El despliegue aplica esas capas en su orden actual y fija al final la pareja de imágenes
   de SAB. Conserva también las imágenes auxiliares en el servidor.
5. Configura estas variables de GitHub Actions a nivel de repositorio.
   `SAB_AWS_REGION`, `SAB_DEPLOY_ROLE_ARN`, `SAB_RELEASE_BUCKET`, `SAB_INSTANCE_ID`,
   `SAB_DOCKERHUB_USER` y `SAB_IMAGE_PLATFORM` (`linux/amd64` o `linux/arm64`).
   En GitHub Free usa el runner estándar y un presupuesto que detenga el uso facturable.
   Habilita el workflow en producción tras ensayar el flujo con una instancia y Supabase de pruebas.

### Migraciones automáticas y recuperación

Instala el script actualizado en `/usr/local/sbin/sab-deploy` antes de enviar la primera
entrega que contenga la plantilla Nginx con el bloqueo de mantenimiento. Ensaya la
actualización y la recuperación en la instancia de pruebas. Reserva espacio privado en
EC2 para los ZIP de `/var/lib/sab-deploy/backups` y aplica la política de conservación
de respaldos. La ventana completa debe caber en el tiempo de ejecución del documento SSM.

Una entrega con huella nueva y archivos de migración centrales o de empresas recién
añadidos entra en mantenimiento bajo el bloqueo de EC2. El script detiene el acceso web
y el scheduler, vacía las dos colas, detiene sus workers y verifica el respaldo PostgreSQL
antes de migrar. Usa la imagen PHP candidata para ejecutar
`php artisan migrate --database=central_migrator --force` y `php artisan tenancy:migrate --force`.
Registra la huella solo cuando ambos terminan. Nginx bloquea las rutas de aplicación
mientras se comprueba el candidato por `/healthz`. Tras validar los servicios, el script
levanta el bloqueo. Las migraciones modificadas, eliminadas o de módulos requieren revisión
y siguen el procedimiento manual específico para esas migraciones.

Para esa revisión, prepara el candidato con `sab-deploy prepare <clave>` y abre una
ventana de mantenimiento bajo el bloqueo indicado más abajo. Detén las escrituras,
verifica el respaldo y aplica la migración con el alcance que corresponda al módulo.
Registra la huella candidata cuando esté validada y vuelve a ejecutar el despliegue
con esa revisión todavía en la punta de `prod`.

Si SSM se interrumpe, confirma que terminó el comando y que no quedan contenedores
temporales de mantenimiento en ejecución antes de intervenir.

- Si falló el respaldo o el drenaje, `sab-deploy recover <clave-activa>` puede reponer
  la entrega anterior mientras la huella coincida y no hayan comenzado las migraciones.
- Si ambas migraciones terminaron y su huella está registrada, usa
  `sab-deploy resume <clave-interrumpida>` para reintentar la activación.
- Si el estado `migration-started` existe y la huella del candidato aún no está registrada,
  conserva el bloqueo de escrituras y el respaldo original. Bajo `flock` en
  `/var/lib/sab-deploy/deploy.lock`, comprueba las migraciones aplicadas en la central
  y cada empresa. Corrige el fallo y completa los dos comandos con el Compose y los
  digests del candidato preparado, o restaura las bases con el procedimiento de recuperación.
  Tras completar ambos comandos, registra la huella del manifiesto candidato con un
  renombre atómico de `schema`. Libera el bloqueo y ejecuta `sab-deploy resume` con
  la clave interrumpida. Si restauraste las bases, verifica la huella previa antes de
  retirar `migration-started` bajo el bloqueo y ejecutar `sab-deploy recover`.
