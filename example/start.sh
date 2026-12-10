#!/bin/sh
set -e
# The app key seals visitors' sandbox keys. Made on first start, so there is no secret to configure.
mkdir -p storage/app/workspaces
[ -s storage/app/app.key ] || php artisan key:generate --show > storage/app/app.key
export APP_KEY="$(cat storage/app/app.key)"
php artisan config:cache
exec frankenphp php-server --root public --listen :80
