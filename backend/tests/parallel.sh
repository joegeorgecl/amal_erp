#!/usr/bin/env bash
# Runs the tests in three groups side by side, each with its own databases, on the throwaway server of tools/testdb-start.sh. From backend/: bash tests/parallel.sh [test files]
cd "$(dirname "$0")/.." && . ../tools/env.sh
workers=3
files=("$@"); [ $# -eq 0 ] && files=(tests/Feature/*Test.php $(ls tests/Unit/*Test.php 2>/dev/null))
bash ../tools/testdb-start.sh || { echo "The test database did not start. See .cache/testdb/server.log"; exit 1; }
export DB_PORT=5434
DB_DATABASE=postgres php artisan tinker --execute='
foreach (range(1, '"$workers"') as $n) {
    if (! DB::connection("central")->select("SELECT 1 FROM pg_database WHERE datname = ?", ["pos_central_{$n}_test"])) {
        DB::connection("central")->statement("CREATE DATABASE pos_central_{$n}_test");
    }
}' || exit 1
logs=$(mktemp -d); pids=()
for n in $(seq 1 $workers); do
  (
    failed=0
    for f in "${files[@]}"; do
      # Every third test of each file, so the groups take about equally long.
      mine=$(grep -oE 'function test\w+' "$f" | awk -v n="$n" -v w="$workers" 'NR % w + 1 == n { printf "%s%s", s, $2; s = "|" }')
      [ -n "$mine" ] || continue
      DB_DATABASE="pos_central_${n}_test" TENANT_DB_PREFIX="pos_test${n}_tenant_" php vendor/bin/phpunit --colors=never --filter "::($mine)\$" "$f" || failed=1
    done > "$logs/$n" 2>&1
    exit $failed
  ) & pids+=($!)
done
status=0
for p in "${pids[@]}"; do wait "$p" || status=1; done
cat "$logs"/* | grep -vE '^(PHPUnit|Runtime|Configuration|$)'
exit $status
