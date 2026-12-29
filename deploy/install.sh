#!/usr/bin/env bash
# Sets up a new Ubuntu 24.04 server. Safe to run again: it keeps the existing settings and data.
#   sudo bash deploy/install.sh yourdomain.com
source "$(dirname "$0")/lib.sh"

main() {
  local domain=${1:-}
  [[ $domain =~ ^([a-z0-9-]+\.)+[a-z]{2,}$ ]] || fail 'give your domain in small letters, for example: sudo bash deploy/install.sh yourdomain.com'
  . /etc/os-release
  [ "$ID $VERSION_ID" = 'ubuntu 24.04' ] || fail "this script is for Ubuntu 24.04, and this is $PRETTY_NAME."
  if ss -ltnpH '( sport = :80 or sport = :443 )' | grep -v '"caddy"' | grep -q .; then
    fail 'another web server already uses port 80 or 443. Use a new server, or remove it first.'
  fi
  if [ -f "$APP/backend/.env" ] && [ "$(setting APP_URL)" != "https://$domain" ]; then
    fail "this server is already set up for $(setting APP_URL). To change that, edit APP_URL in $APP/backend/.env first."
  fi

  say 'Installing PostgreSQL, PHP, Node and Caddy'
  apt-get update -q
  apt-get install -yq ca-certificates curl gnupg git unzip openssl software-properties-common postgresql-common cron
  /usr/share/postgresql-common/pgdg/apt.postgresql.org.sh -y
  add-apt-repository -y ppa:ondrej/php
  curl -fsSL https://deb.nodesource.com/setup_24.x | bash -
  curl -fsSL https://dl.cloudsmith.io/public/caddy/stable/gpg.key | gpg --dearmor --yes -o /usr/share/keyrings/caddy-stable-archive-keyring.gpg
  curl -fsSL https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt > /etc/apt/sources.list.d/caddy-stable.list
  chmod a+r /usr/share/keyrings/caddy-stable-archive-keyring.gpg /etc/apt/sources.list.d/caddy-stable.list
  apt-get update -q
  apt-get install -yq postgresql-17 nodejs caddy php8.4-{fpm,cli,pgsql,intl,mbstring,xml,bcmath,curl,zip}
  if [ ! -x /usr/local/bin/composer ]; then
    local setup; setup=$(mktemp)
    curl -fsSL https://getcomposer.org/installer -o "$setup"
    [ "$(curl -fsSL https://composer.github.io/installer.sig)" = "$(sha384sum "$setup" | cut -d' ' -f1)" ] || fail 'the Composer download is damaged. Run the script again.'
    $PHP "$setup" --quiet --install-dir=/usr/local/bin --filename=composer
    rm "$setup"
  fi

  say 'Preparing the database and settings'
  systemctl enable --now postgresql
  # Ubuntu leaves this out when the server already has another version of PostgreSQL.
  pg_lsclusters -h | grep -qE '^17 +main ' || pg_createcluster 17 main
  systemctl start postgresql@17-main
  local port; port=$(pg_lsclusters -h | awk '$1 == 17 && $2 == "main" { print $3 }')
  [ -n "$port" ] || fail 'PostgreSQL 17 did not start.'
  if [ ! -f "$APP/backend/.env" ]; then
    (
      umask 077
      sed -e "s|{{DOMAIN}}|$domain|g" -e "s|{{DB_PORT}}|$port|" -e "s|{{DB_PASSWORD}}|$(openssl rand -hex 24)|" -e "s|{{APP_KEY}}|base64:$(openssl rand -base64 32)|" \
        "$APP/deploy/env.example" > "$APP/backend/.env.new"
    )
    chown root:www-data "$APP/backend/.env.new"
    chmod 640 "$APP/backend/.env.new"
    mv "$APP/backend/.env.new" "$APP/backend/.env"
  fi
  # This user may create databases, because every new shop gets one, but it is not an administrator of the server.
  runuser -u postgres -- psql -p "$port" -qv ON_ERROR_STOP=1 <<SQL
SELECT 'CREATE ROLE pos_erp LOGIN CREATEDB' WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'pos_erp') \gexec
ALTER ROLE pos_erp PASSWORD '$(setting DB_PASSWORD)';
SELECT 'CREATE DATABASE pos_central OWNER pos_erp TEMPLATE template0 ENCODING ''UTF8''' WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = 'pos_central') \gexec
SQL

  install -m 644 "$APP/deploy/php-fpm.conf" /etc/php/8.4/fpm/pool.d/pos-erp.conf
  systemctl enable $PHP-fpm
  systemctl restart $PHP-fpm
  build

  say 'Starting the web server and the daily backup'
  sed -e "s|{{APP}}|$APP|g" -e "s|{{DOMAIN}}|$domain|g" "$APP/deploy/Caddyfile" > /etc/caddy/Caddyfile
  # Only for trying this script out: certificates that browsers do not trust.
  [ -z "${LOCAL_CERTS:-}" ] || sed -i '1i {\n\tlocal_certs\n}\n' /etc/caddy/Caddyfile
  caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile
  systemctl enable caddy
  systemctl restart caddy
  printf '# Written by deploy/install.sh\nPATH=/usr/sbin:/usr/bin:/sbin:/bin\n30 2 * * * root bash %s/deploy/backup.sh >> /var/log/pos-erp-backup.log 2>&1\n' "$APP" > /etc/cron.d/pos-erp-backup

  say 'Finished'
  echo "Now create your Super Admin (it asks for a password):"
  echo "  cd $APP/backend && sudo -u www-data $PHP artisan platform:create-admin you@example.com \"Your name\""
  echo "Then open https://$domain/admin. Shops sign in at https://$domain"
}
main "$@"
exit
