# Shared by the scripts in this folder.
set -Eeuo pipefail
APP=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
PHP=php8.4
export COMPOSER_ALLOW_SUPERUSER=1 DEBIAN_FRONTEND=noninteractive

say() { printf '\n== %s\n' "$*"; }
fail() { printf 'Stopped: %s\n' "$*" >&2; exit 1; }
[ "$(id -u)" -eq 0 ] || fail 'run this as root (put sudo in front).'

# Artisan runs as the web user, so that every file it makes can be used by the site.
artisan() { (cd "$APP/backend" && runuser -u www-data -- $PHP artisan "$@"); }

setting() { sed -n "s/^$1=//p" "$APP/backend/.env" | head -1 | tr -d '"'; }

# Libraries, screens, database changes and caches. Used by a first install and by every update.
build() {
  say 'Installing PHP libraries'
  (cd "$APP/backend" && $PHP /usr/local/bin/composer install --no-dev --optimize-autoloader --no-interaction --no-progress --no-scripts)
  install -d -o www-data -g www-data "$APP"/backend/storage/{app,logs} "$APP"/backend/storage/framework/{cache/data,sessions,views,testing}
  chown -R www-data:www-data "$APP/backend/storage" "$APP/backend/bootstrap/cache"
  rm -f "$APP"/backend/bootstrap/cache/*.php # made for the previous version
  artisan package:discover

  say 'Building the screens'
  (cd "$APP/frontend" && npm ci --no-audit --no-fund && npm run build)

  say 'Updating the databases'
  artisan migrate --force
  artisan tenants:migrate --force
  artisan tenants:run companies:setup

  artisan config:cache
  artisan route:cache
  systemctl reload $PHP-fpm
}
