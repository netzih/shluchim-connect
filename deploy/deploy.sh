#!/usr/bin/env bash
# Deploys this project to the server described in .env.deploy, which is not committed. Example:
#   DEPLOY_HOST=my-server                                  (an SSH host or alias)
#   DEPLOY_DIR=/var/www/vhosts/example.com/connect.example.com
#   DEPLOY_PHP=/opt/plesk/php/8.4/bin/php
# Usage: deploy/deploy.sh [--vendor]   (--vendor rebuilds and uploads production dependencies)
set -euo pipefail

cd "$(dirname "$0")/.."

if [[ ! -f .env.deploy ]]; then
    echo "Missing .env.deploy; see the example at the top of deploy/deploy.sh." >&2
    exit 1
fi
source ./.env.deploy
HOST=${DEPLOY_HOST:?Set DEPLOY_HOST in .env.deploy}
DIR=${DEPLOY_DIR:?Set DEPLOY_DIR in .env.deploy}
PHP=${DEPLOY_PHP:?Set DEPLOY_PHP in .env.deploy}

npm run build >/dev/null

if [[ "${1:-}" == "--vendor" ]]; then
    # The server's composer cannot reach GitHub, so production dependencies are built here.
    BUILD=$(mktemp -d)
    cp composer.json composer.lock "$BUILD"/
    (cd "$BUILD" && composer install --no-dev -o -n --no-scripts -q)
    rsync -az --delete "$BUILD/vendor/" "$HOST:$DIR/vendor/"
    rm -rf "$BUILD"
fi

rsync -az --delete \
    --exclude='.git/' --exclude='vendor/' --exclude='node_modules/' --exclude='.env' --exclude='.env.*' \
    --exclude='database/*.sqlite*' --exclude='storage/app/' --exclude='storage/logs/*' --exclude='storage/framework/cache/data/*' \
    --exclude='storage/framework/sessions/*' --exclude='storage/framework/views/*' --exclude='bootstrap/cache/*.php' \
    --exclude='public/storage' --exclude='public/css/filament/' --exclude='public/js/filament/' --exclude='public/fonts/filament/' \
    --exclude='.claude/' --exclude='.mcp.json' --exclude='tests/' --exclude='.phpunit.result.cache' --exclude='public/hot' \
    --exclude='.php-version' --exclude='.php-ini' \
    ./ "$HOST:$DIR/"

# The cached config is rebuilt by optimize; clear it first so a newly added package never boots against a stale copy.
ssh "$HOST" "cd $DIR && rm -f bootstrap/cache/config.php && $PHP artisan package:discover -q && $PHP artisan migrate --force -n && $PHP artisan filament:assets -q && ([ -L public/storage ] || $PHP artisan storage:link -q) && $PHP artisan optimize -q && $PHP artisan queue:restart -q && $PHP artisan reverb:restart -q"
echo "Deployed."
