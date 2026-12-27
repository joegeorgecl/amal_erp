#!/usr/bin/env bash
# A throwaway database server for tests on port 5434. It skips crash safety to be fast, so never keep real data in it.
cd "$(dirname "$0")/.."
PG=tools/postgres/node_modules/@embedded-postgres/windows-x64/native/bin
DATA=.cache/testdb
[ -f $DATA/PG_VERSION ] || $PG/initdb.exe -D $DATA -U postgres -A trust -E UTF8 --locale=C --no-sync >/dev/null || exit 1
$PG/pg_ctl.exe -D $DATA status >/dev/null 2>&1 && exit 0
$PG/pg_ctl.exe -D $DATA -l $DATA/server.log -w -o "-p 5434 -c listen_addresses=127.0.0.1 -c fsync=off -c full_page_writes=off -c synchronous_commit=off -c autovacuum=off -c max_wal_size=4GB" start >/dev/null 2>&1 </dev/null
