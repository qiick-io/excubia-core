#!/usr/bin/env bash
# Exercise the exact-ratio gate with recorded counts. No Pest or coverage driver is needed.
set -euo pipefail

cd "$(dirname "$0")/.."
temporary=$(mktemp -d)
trap 'rm -rf "$temporary"' EXIT
previous=$temporary/previous.tsv
baseline=$temporary/baseline.tsv
declaration_only_files=$temporary/declaration-only-files.txt
scores=$temporary/scores.tsv

assert_result() {
  local expected=$1 description=$2 output status=0
  output=$(awk -f scripts/check-mutation-scores.awk "$previous" "$baseline" "$declaration_only_files" "$scores" 2>&1) || status=$?
  if [[ $status != "$expected" ]]; then
    printf '%s: expected exit %s, got %s\n%s\n' "$description" "$expected" "$status" "$output" >&2
    exit 1
  fi
}

: > "$previous"
printf '# Temporary baseline\nsrc/First.php\t7\t8\n' > "$baseline"
printf 'src/Third.php\n' > "$declaration_only_files"
printf 'src/First.php\t7\t8\nsrc/Second.php\t19\t20\nsrc/Third.php\t0\t0\n' > "$scores"
assert_result 0 'Initial evidence matches the exception and the other classes pass'

: > "$declaration_only_files"
assert_result 1 'A source file outside the declaration list must produce mutations'

printf 'malformed path\nsrc/Third.php\n' > "$declaration_only_files"
assert_result 1 'Malformed declaration paths fail even if measured sources are listed'
: > "$declaration_only_files"

printf 'src/First.php\t8\t9\n' > "$scores"
assert_result 1 'An initial floor must match the measurement'

cp "$baseline" "$previous"
assert_result 1 'An improved score must raise the established floor'
printf '# Temporary baseline\nsrc/First.php\t8\t9\n' > "$baseline"
assert_result 0 'Raising the established floor to the measured score succeeds'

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
