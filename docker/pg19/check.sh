#!/bin/sh
set -eu
export PGHOST=127.0.0.1 PGUSER=sab19_admin PGDATABASE=postgres
export PGPASSWORD="$(cat /run/secrets/admin)"
if PGPASSWORD=incorrect psql -Xw -c 'SELECT 1' >/dev/null 2>&1; then
    echo 'Se aceptó una credencial incorrecta' >&2
    exit 1
fi
psql -Xw -v ON_ERROR_STOP=1 -At
psql -Xw -Atc 'SELECT system_identifier FROM pg_control_system()'
