#!/bin/sh
set -eu

if [ -z "${APP_KEY:-}" ]; then
    echo 'APP_KEY ausente. Configure uma chave persistente no ambiente do container.' >&2
    exit 1
fi

php artisan config:clear

case "${RUN_MIGRATIONS:-true}" in
    true) php artisan migrate --force ;;
    false) ;;
    *) echo 'RUN_MIGRATIONS deve ser true ou false.' >&2; exit 1 ;;
esac

php-fpm -D
exec nginx -g 'daemon off;'
