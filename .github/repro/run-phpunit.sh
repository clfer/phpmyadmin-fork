#!/usr/bin/env bash
# Runs the unit suite once and keeps everything compare-runs.php reads.
# Usage: run-phpunit.sh <group>-<number> [PHPUnit or ParaTest options]
# BIN: program to run. HISTORY: test run history to restore before the run. TIMED=1: keep the wall and CPU times.
set -u
name=$1; shift
dir=build/runs/$name
mkdir -p "$dir" build/.phpunit.cache
if [ -n "${HISTORY:-}" ]; then
    rm -rf build/.phpunit.cache && mkdir -p build/.phpunit.cache
    cp "$HISTORY" build/.phpunit.cache/test-run-history
fi
start=$(date +%s.%N)
timeout --kill-after=10 "${LIMIT:-180}" php -d memory_limit=1G "${BIN:-vendor/bin/phpunit}" \
    --testsuite unit --no-coverage --random-seed "$SEED" --display-all-issues \
    --colors=never --no-progress --log-junit "$dir/junit.xml" "$@" > "$dir/output.txt" 2>&1
code=$?
end=$(date +%s.%N)
echo "$code" > "$dir/exit-code"
seconds=$(awk "BEGIN { printf \"%.2f\", $end - $start }")
if [ -n "${TIMED:-}" ]; then
    echo "$seconds" > "$dir/wall-time"
    # The second line of "times" is the user and system time of the finished child processes.
    times > "$dir/times" # not in a pipe: a subshell has no child times of its own
    awk 'NR == 2 { split($1, u, /[ms]/); split($2, s, /[ms]/); printf "%.2f\n", u[1] * 60 + u[2] + s[1] * 60 + s[2] }' "$dir/times" > "$dir/cpu-time"
fi
echo "$name: exit $code, $seconds s, $(tail -n 1 "$dir/output.txt")"
