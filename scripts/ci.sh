#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
# Os testes sempre usam SQLite em memória, independentemente do .env local.
export APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory:
export CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
export APP_KEY="$(php -r 'echo "base64:".base64_encode(random_bytes(32));')"
bash scripts/test-deploy.sh
composer validate --no-check-publish
composer install --prefer-dist --no-interaction --no-progress
./vendor/bin/pint --test
composer test
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress --no-scripts
mkdir -p build
# Allowlist: não inclui .env, storage, bancos locais ou credenciais do Composer.
tar -czf build/backend.tar.gz \
  --exclude='bootstrap/cache/*.php' --exclude='public/storage' --exclude='public/hot' \
  --exclude='database/*.sqlite*' --exclude='database/*.db' \
  --exclude='public/uploads' --exclude='vendor/**/tests' --exclude='vendor/**/Tests' \
  app bootstrap config database resources routes public/index.php public/.htaccess public/favicon.ico public/robots.txt vendor artisan composer.json composer.lock
source scripts/artifact.sh
validation=$(mktemp -d)
trap 'rm -rf -- "$validation"' EXIT
validate_artifact backend build/backend.tar.gz "$validation/manifest"
printf 'Artefato criado: build/backend.tar.gz\n'
