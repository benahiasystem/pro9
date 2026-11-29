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
YAML
    layers+=(-f "$path/release-images.yml")
    SAB_RUNTIME_ENV_FILE="$config/runtime.env" SAB_PHP_IMAGE="$php_image" SAB_NGINX_IMAGE="$nginx_image" \
        docker compose -p sab-production --env-file "$compose_env" "${layers[@]}" "$@"
}

activate() {
    local path=$1 attempt
    compose "$path" up -d --pull never --wait --wait-timeout 120 || return 1
    compose "$path" exec -T php php artisan sab:check-production || return 1
    for attempt in {1..15}; do
        if [[ "$(curl -sS --max-time 5 -o /dev/null -w '%{http_code}' "$SAB_HEALTH_URL")" == 204 ]]; then
            return 0
        fi
        sleep 4
    done
    return 1
}

command=${1:-}
key=${2:-}
valid_key "$key" || fail 'Identificador de entrega inválido.'
release="$state/releases/$key"
stage=''
docker_config=''
cleanup() {
    if [[ -n "$stage" ]]; then rm -rf -- "$stage"; fi
    if [[ -n "$docker_config" ]]; then rm -rf -- "$docker_config"; fi
}
trap cleanup EXIT

if [[ "$command" == resume ]]; then
    [[ -f "$state/in-progress" && -f "$state/schema" ]] || fail 'No hay una activación pendiente.'
    [[ "$key" == "$(cat "$state/in-progress")" ]] || fail 'Indique la entrega interrumpida.'
    load_release "$release" && [[ "$schema" == "$(cat "$state/schema")" ]] ||
        fail 'La entrega es incompatible con el esquema registrado.'
    activate "$release" || fail 'Falló la activación de la entrega.'
    record active "$key"
    rm -f "$state/in-progress"
    exit 0
fi

if [[ "$command" == recover ]]; then
    [[ -f "$state/in-progress" && -f "$state/active" && -f "$state/schema" ]] ||
        fail 'No hay una activación pendiente con línea base.'
    [[ "$key" == "$(cat "$state/active")" ]] || fail 'Indique la revisión activa registrada.'
    load_release "$release" && [[ "$schema" == "$(cat "$state/schema")" ]] ||
        fail 'La revisión activa es incompatible con el esquema registrado.'
    activate "$release" || fail 'Falló la recuperación de la revisión anterior.'
    rm -f "$state/in-progress"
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
    [[ "$schema" == "$(cat "$state/schema")" ]] || fail "La entrega $key requiere una ventana de migración."
fi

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

record in-progress "$key"
if activate "$release"; then
    record active "$key"
    rm -f "$state/in-progress"
    printf 'Entrega activa: %s\n' "$key"
    exit 0
fi

if [[ "$previous_schema" == "$(cat "$state/schema")" ]] && activate "$previous_path"; then
    rm -f "$state/in-progress"
    fail "Falló la entrega $key. Se restauró $previous."
fi
fail "Falló la entrega $key. Se requiere recuperación en EC2."
