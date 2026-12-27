#!/usr/bin/env bash
cd "$(dirname "$0")/.."
PG=tools/postgres/node_modules/@embedded-postgres/windows-x64/native/bin
$PG/pg_ctl.exe -D pgdata status >/dev/null 2>&1 && { echo "PostgreSQL already running"; exit 0; }
$PG/pg_ctl.exe -D pgdata -l pgdata/server.log -w start >/dev/null 2>&1 </dev/null && echo "PostgreSQL started on 127.0.0.1:5433"
