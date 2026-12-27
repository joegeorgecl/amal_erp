#!/usr/bin/env bash
# Saves every database and the settings in /var/backups/pos-erp, and keeps the last 14 days. Runs every night.
source "$(dirname "$0")/lib.sh"

main() {
  umask 077
  local root=/var/backups/pos-erp port central prefix name
  local target; target=$root/$(date +%Y-%m-%d_%H%M%S)
  port=$(setting DB_PORT) central=$(setting DB_DATABASE) prefix=$(setting TENANT_DB_PREFIX)
  mkdir -p "$target.unfinished"
  cp "$APP/backend/.env" "$target.unfinished/env"
  runuser -u postgres -- psql -p "$port" -Atqc "SELECT datname FROM pg_database WHERE datname = '$central' OR starts_with(datname, '$prefix') ORDER BY 1" > "$target.unfinished/databases"
  while read -r name; do
    runuser -u postgres -- pg_dump -p "$port" -Fc "$name" < /dev/null > "$target.unfinished/$name.dump"
  done < "$target.unfinished/databases"
  # Only a complete backup gets its final name, and only then are old ones removed.
  mv "$target.unfinished" "$target"
  find "$root" -mindepth 1 -maxdepth 1 -type d -name '20??-??-??_*' -mtime +14 -exec rm -rf {} +
  echo "$(date '+%F %T') saved $(wc -l < "$target/databases") databases in $target ($(du -sh "$target" | cut -f1))"
}
main "$@"
exit
