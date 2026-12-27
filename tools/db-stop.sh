#!/usr/bin/env bash
cd "$(dirname "$0")/.."
tools/postgres/node_modules/@embedded-postgres/windows-x64/native/bin/pg_ctl.exe -D pgdata -m fast stop
