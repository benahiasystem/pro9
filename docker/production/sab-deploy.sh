#!/usr/bin/env bash
set -euo pipefail
umask 077

readonly state=/var/lib/sab-deploy
readonly config=/etc/sab
source "$config/deploy.env"
readonly compose_env=${SAB_COMPOSE_ENV_FILE:-"$config/compose.env"}
[[ "$compose_env" == "$config/"* && -f "$compose_env" ]] || {
    echo 'Archivo de entorno de Compose inválido.' >&2
    exit 1
}
: "${AWS_REGION:?}" "${RELEASE_BUCKET:?}" "${DOCKERHUB_USER:?}" "${SAB_HEALTH_URL:?}"
export AWS_REGION

mkdir -p "$state/releases"
exec 9>"$state/deploy.lock"
flock -n 9 || { echo 'Hay otra operación de entrega en curso.' >&2; exit 1; }
install -d -m 0755 "$state/maintenance"

valid_key() { [[ "$1" =~ ^[0-9a-f]{40}/[0-9]+-[0-9]+$ ]]; }
valid_hash() { [[ "$1" =~ ^[0-9a-f]{64}$ ]]; }
fail() { echo "$1" >&2; exit 1; }
record() {
    printf '%s\n' "$2" > "$state/$1.tmp"
    mv -f "$state/$1.tmp" "$state/$1"
}

load_release() {
    local path=$1 field image digest expected
    sha=$(jq -er .sha "$path/manifest.json") || return 1
    [[ "$sha" =~ ^[a-f0-9]{40}$ ]] || return 1
    schema=$(jq -er .schema "$path/manifest.json") || return 1
    valid_hash "$schema" || return 1
    for field in php nginx; do
        image=$(jq -er ".$field" "$path/manifest.json") || return 1
        if [[ "$path" == "$state/releases/"*/0-0 ]]; then
            if [[ "$image" == "sab-$field:${sha:0:9}" ]]; then
                expected=$(jq -er ".${field}_id" "$path/manifest.json") || return 1
                [[ "$expected" =~ ^sha256:[a-f0-9]{64}$ ]] || return 1
                [[ "$(docker image inspect --format '{{.Id}}' "$image")" == "$expected" ]] || return 1
                if [[ "$field" == php ]]; then php_image=$image; else nginx_image=$image; fi
                continue
            fi
            [[ "$image" =~ ^[a-z0-9./:_-]+@sha256: ]] || return 1
        else
            [[ "$image" == "docker.io/$DOCKERHUB_USER/sab@sha256:"* ]] || return 1
        fi
        digest=${image##*:}
        valid_hash "$digest" || return 1
        if [[ "$field" == php ]]; then php_image=$image; else nginx_image=$image; fi
    done
    for field in compose centrifugo; do
        digest=$(jq -er ".$field" "$path/manifest.json") || return 1
        valid_hash "$digest" || return 1
        if [[ "$field" == compose ]]; then
            printf '%s  %s\n' "$digest" "$path/compose.yml"
        else
            printf '%s  %s\n' "$digest" "$path/docker/centrifugo/config.json"
        fi
    done | sha256sum --check --status || return 1
}

compose() {
    local path=$1
    shift
    local override
    local -a layers=(-f "$path/compose.yml")
    load_release "$path" || return 1
    for override in "${SAB_COMPOSE_IPV6_FILE:-}" "${SAB_COMPOSE_AWS_FILE:-}"; do
        if [[ -n "$override" ]]; then
            [[ "$override" == /etc/sab/* && -f "$override" ]] || return 1
            layers+=(-f "$override")
        fi
    done
    cat > "$path/release-images.yml" <<'YAML'
services:
  php:
    image: ${SAB_PHP_IMAGE:?}
  worker:
    image: ${SAB_PHP_IMAGE:?}
  storage-worker:
    image: ${SAB_PHP_IMAGE:?}
  scheduler:
    image: ${SAB_PHP_IMAGE:?}
  nginx:
    image: ${SAB_NGINX_IMAGE:?}
    volumes:
      - type: bind
        source: ${SAB_DEPLOY_MAINTENANCE_DIR:?}
        target: /run/sab-maintenance
        read_only: true
        bind:
          create_host_path: false
YAML
    layers+=(-f "$path/release-images.yml")
    SAB_RUNTIME_ENV_FILE="$config/runtime.env" SAB_PHP_IMAGE="$php_image" SAB_NGINX_IMAGE="$nginx_image" \
        SAB_DEPLOY_MAINTENANCE_DIR="$state/maintenance" \
        docker compose -p sab-production --env-file "$compose_env" "${layers[@]}" "$@"
}

activate() {
    local path=$1 attempt
    shift
    compose "$path" up -d --pull never --wait --wait-timeout 120 "$@" || return 1
    compose "$path" exec -T php php artisan sab:check-production || return 1
    for attempt in {1..15}; do
        if [[ "$(curl -sS --max-time 5 -o /dev/null -w '%{http_code}' "$SAB_HEALTH_URL")" == 204 ]]; then
            return 0
        fi
        sleep 4
    done
    return 1
}

activate_after_migration() {
    activate "$1" php nginx || return 1
    if ! activate "$1"; then
        compose "$1" stop scheduler worker storage-worker ||
            echo 'No se pudieron detener todos los productores de escrituras.' >&2
        return 1
    fi
}

finish_activation() {
    record active "$key"
    sync -f "$state"
    rm -f "$state/migration-started" "$state/maintenance/active" "$state/in-progress"
    printf 'Entrega activa: %s\n' "$key"
}

maintenance_run() {
    local path=$1
    shift
    compose "$path" run --rm -T --no-deps --pull never maintenance "$@"
}

migration_inventory() {
    docker run --rm --pull never --network none --entrypoint bash "$1" -euo pipefail -c '
        export LC_ALL=C
        find database/migrations -type f -exec sha256sum {} +
        find modules -ipath "*/database/migrations/*" -type f -exec sha256sum {} +
    ' | LC_ALL=C sort
}

check_migration_changes() {
    local before after added
    before=$(migration_inventory "$1") || return 1
    after=$(migration_inventory "$2") || return 1
    [[ -n "$before" && -z "$(LC_ALL=C comm -23 <(printf '%s\n' "$before") <(printf '%s\n' "$after"))" ]] ||
        fail 'La entrega modifica o elimina migraciones existentes. Revise las migraciones antes de activarla.'
    added=$(LC_ALL=C comm -13 <(printf '%s\n' "$before") <(printf '%s\n' "$after"))
    if [[ -z "$added" ]] || LC_ALL=C grep -qEv '^[[:xdigit:]]{64}  database/migrations/(tenant/)?[^/]*_[^/]*\.php$' <<< "$added"; then
        fail 'La huella cambió fuera de las migraciones centrales o de empresas. Revise la entrega.'
    fi
}

wait_for_empty_queues() {
    maintenance_run "$1" php -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $deadline = time() + (int) $argv[1];
        do {
            $normal = $app["queue"]->connection("database")->size();
            $storage = $app["queue"]->connection("storage-admin")->size();
            if ($normal === 0 && $storage === 0) {
                exit(0);
            }
            if (time() >= $deadline) {
                fwrite(STDERR, "Quedan trabajos pendientes: {$normal} en la cola principal y {$storage} en almacenamiento.\n");
                exit(1);
            }
            sleep(5);
        } while (true);
    ' -- "$2"
}

backup_databases() {
    local path=$1 output backup_path expected final
    mkdir -p "$state/backups"
    final="$state/backups/${key//\//-}.zip"
    [[ ! -e "$final" ]] || fail 'Ya existe un respaldo para esta entrega.'
    backup_container="sab-db-backup-${key##*/}-$$"
    backup_tmp=$(mktemp "$state/backups/.postgresql.XXXXXXXX")
    output=$(compose "$path" run -T --no-deps --pull never --name "$backup_container" maintenance sh -ec '
        php artisan down >&2
        path=$(php artisan bk:bd todos --quiesced) || { printf "%s\n" "$path" >&2; exit 1; }
        sha256sum "$path"
    ') || fail 'Falló el respaldo PostgreSQL. Las migraciones no comenzaron.'
    read -r expected backup_path <<< "$output"
    valid_hash "$expected" &&
        [[ "$backup_path" =~ ^/var/www/sab/storage/app/backups/zip/postgresql-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\.zip$ ]] ||
        fail 'El respaldo no produjo un archivo PostgreSQL válido.'
    docker cp "$backup_container:$backup_path" "$backup_tmp"
    chmod 0600 "$backup_tmp"
    [[ -s "$backup_tmp" ]] && printf '%s  %s\n' "$expected" "$backup_tmp" | sha256sum --check --status ||
        fail 'La copia del respaldo de PostgreSQL no coincide con el archivo original.'
    mv -- "$backup_tmp" "$final"
    backup_tmp=''
    sync -f "$final"
    docker rm "$backup_container" >/dev/null
    backup_container=''
    printf 'Respaldo verificado: %s\n' "$final"
}

command=${1:-}
key=${2:-}
valid_key "$key" || fail 'Identificador de entrega inválido.'
release="$state/releases/$key"
stage=''
docker_config=''
backup_container=''
backup_tmp=''
cleanup() {
    if [[ -n "$backup_container" ]]; then docker rm -f "$backup_container" >/dev/null 2>&1 || true; fi
    if [[ -n "$backup_tmp" ]]; then rm -f -- "$backup_tmp"; fi
    if [[ -n "$stage" ]]; then rm -rf -- "$stage"; fi
    if [[ -n "$docker_config" ]]; then rm -rf -- "$docker_config"; fi
}
trap cleanup EXIT

if [[ "$command" == resume ]]; then
    [[ -f "$state/in-progress" && -f "$state/schema" ]] || fail 'No hay una activación pendiente.'
    [[ "$key" == "$(cat "$state/in-progress")" ]] || fail 'Indique la entrega interrumpida.'
    load_release "$release" && [[ "$schema" == "$(cat "$state/schema")" ]] ||
        fail 'La entrega es incompatible con el esquema registrado.'
    if [[ -f "$state/maintenance/active" ]]; then
        activate_after_migration "$release" || fail 'Falló la activación de la entrega migrada.'
    else
        activate "$release" || fail 'Falló la activación de la entrega.'
    fi
    finish_activation
    exit 0
fi

if [[ "$command" == recover ]]; then
    [[ -f "$state/in-progress" && -f "$state/active" && -f "$state/schema" ]] ||
        fail 'No hay una activación pendiente con línea base.'
    [[ "$key" == "$(cat "$state/active")" ]] || fail 'Indique la revisión activa registrada.'
    [[ ! -e "$state/migration-started" ]] || fail 'Las migraciones comenzaron. Verifique la base antes de recuperar la entrega anterior.'
    load_release "$release" && [[ "$schema" == "$(cat "$state/schema")" ]] ||
        fail 'La revisión activa es incompatible con el esquema registrado.'
    activate "$release" || fail 'Falló la recuperación de la revisión anterior.'
    finish_activation
    exit 0
fi

[[ "$command" == prepare || "$command" == apply ]] || fail 'Use prepare, apply, recover o resume.'
[[ "${key##*/}" != 0-0 ]] || fail 'Identificador reservado para la línea base.'
[[ ! -e "$state/in-progress" ]] || fail 'Hay una activación interrumpida. Revisar el estado en EC2.'
if [[ ! -d "$release" ]]; then
    stage=$(mktemp -d "$state/releases/.download.XXXXXXXX")
    mkdir -p "$stage/docker/centrifugo" "${release%/*}"
    aws s3 cp --only-show-errors "s3://$RELEASE_BUCKET/releases/$key/manifest.json" "$stage/manifest.json"
    aws s3 cp --only-show-errors "s3://$RELEASE_BUCKET/releases/$key/compose.yml" "$stage/compose.yml"
    aws s3 cp --only-show-errors "s3://$RELEASE_BUCKET/releases/$key/centrifugo.json" "$stage/docker/centrifugo/config.json"
    load_release "$stage" && [[ "$sha" == "${key%/*}" ]] || fail 'Paquete de entrega inválido.'
    mv "$stage" "$release"
    stage=''
fi
load_release "$release" && [[ "$sha" == "${key%/*}" ]] || fail 'Paquete de entrega inválido.'

if [[ "$command" == apply ]]; then
    [[ -f "$state/active" && -f "$state/schema" ]] || fail 'Registrar la línea base antes de desplegar.'
fi

candidate_schema=$schema
candidate_php=$php_image
candidate_nginx=$nginx_image
docker_config=$(mktemp -d)
export DOCKER_CONFIG="$docker_config"
docker login docker.io --username "$DOCKERHUB_USER" --password-stdin < "$config/dockerhub-pull.token"
compose "$release" config --quiet
docker pull "$php_image"
docker pull "$nginx_image"
for image in "$php_image" "$nginx_image"; do
    [[ "$(docker image inspect --format '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$image")" == "$sha" ]] ||
        fail 'La revisión de la imagen no coincide con el manifiesto.'
done
if [[ "$command" == prepare ]]; then
    printf 'Entrega preparada en %s\n' "$release"
    exit 0
fi

previous=$(cat "$state/active")
valid_key "$previous" || fail 'Identificador de última revisión inválido.'
if [[ "$previous" == "$key" ]]; then
    activate "$release" || fail 'Falló la comprobación de la revisión activa.'
    exit 0
fi
previous_path="$state/releases/$previous"
load_release "$previous_path" || fail 'La revisión anterior no se puede validar.'
previous_schema=$schema
registered_schema=$(cat "$state/schema")

if [[ "$candidate_schema" != "$registered_schema" ]]; then
    [[ "$previous_schema" == "$registered_schema" ]] || fail 'La revisión activa no coincide con el esquema registrado.'
    check_migration_changes "$php_image" "$candidate_php"
    docker run --rm --pull never --network none --entrypoint grep "$candidate_nginx" \
        -Fq 'if (-f $sab_maintenance_file) { return 503; }' /etc/nginx/templates/default.conf.template ||
        fail 'La imagen Nginx candidata no admite el bloqueo de mantenimiento.'
    compose "$previous_path" --profile maintenance config --quiet
    compose "$release" --profile maintenance config --quiet

    record in-progress "$key"
    record maintenance/active "$key"
    printf 'Iniciando mantenimiento para %s\n' "$key"
    compose "$previous_path" stop nginx php scheduler
    wait_for_empty_queues "$previous_path" 900 || fail 'Las colas no terminaron de drenar. Revise los workers en EC2.'
    compose "$previous_path" stop worker storage-worker
    wait_for_empty_queues "$previous_path" 0 || fail 'Quedaron trabajos en cola tras detener los workers.'
    backup_databases "$previous_path"

    record migration-started "$key"
    sync -f "$state"
    maintenance_run "$release" php artisan migrate --database=central_migrator --force --no-interaction ||
        fail 'Falló la migración central. El acceso sigue bloqueado.'
    maintenance_run "$release" php artisan tenancy:migrate --force --no-interaction ||
        fail 'Falló la migración de empresas. El acceso sigue bloqueado.'
    record schema "$candidate_schema"
    sync -f "$state"

    activate_after_migration "$release" || fail 'Falló la activación de la entrega migrada. El acceso sigue bloqueado.'
    finish_activation
    exit 0
fi

record in-progress "$key"
if activate "$release"; then
    finish_activation
    exit 0
fi

if [[ "$previous_schema" == "$(cat "$state/schema")" ]] && activate "$previous_path"; then
    rm -f "$state/in-progress"
    fail "Falló la entrega $key. Se restauró $previous."
fi
fail "Falló la entrega $key. Se requiere recuperación en EC2."
