#!/usr/bin/env bash
# Exercise the exact-ratio gate with recorded counts. No Pest or coverage driver is needed.
set -euo pipefail

cd "$(dirname "$0")/.."
temporary=$(mktemp -d)
trap 'rm -rf "$temporary"' EXIT
previous=$temporary/previous.tsv
baseline=$temporary/baseline.tsv
scores=$temporary/scores.tsv

assert_result() {
  local expected=$1 description=$2 output status=0
  output=$(awk -v verify_seed="${verify_seed:-true}" -f scripts/check-mutation-scores.awk "$previous" "$baseline" "$scores" 2>&1) || status=$?
  if [[ $status != "$expected" ]]; then
    printf '%s: expected exit %s, got %s\n%s\n' "$description" "$expected" "$status" "$output" >&2
    exit 1
  fi
}

: > "$previous"
printf '# Temporary baseline\nsrc/First.php\t7\t8\n' > "$baseline"
printf 'src/First.php\t7\t8\nsrc/Second.php\t19\t20\nsrc/Third.php\t0\t0\n' > "$scores"
assert_result 0 'Initial evidence matches the exception and the other classes pass'

printf 'src/First.php\t8\t9\n' > "$scores"
assert_result 1 'Initial evidence must match the exception exactly'
verify_seed=false assert_result 0 'The first promotion to main can inherit an improved score'

cp "$baseline" "$previous"
assert_result 0 'An improvement below 95% meets the established floor'

printf 'src/First.php\t6\t8\n' > "$scores"
assert_result 1 'A regression below the established floor fails'

printf '# Temporary baseline\nsrc/First.php\t6\t8\n' > "$baseline"
assert_result 1 'Lowering the floor fails the ratchet'

cp "$previous" "$baseline"
printf 'src/Second.php\t9\t10\n' >> "$baseline"
printf 'src/Second.php\t9\t10\n' > "$scores"
assert_result 1 'Adding a class fails the ratchet'

cp "$previous" "$baseline"
printf 'src/First.php\t19\t20\n' > "$scores"
assert_result 1 'A passing class cannot retain an exception'

printf '# Temporary baseline\n' > "$baseline"
assert_result 0 'Dropping the exception for a passing class succeeds'
