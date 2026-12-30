#!/usr/bin/env bash
# Adapted from qiick-io/laravel-access scripts/mutate-per-class.sh at 26eb653.
set -euo pipefail

cd "$(dirname "$0")/.."

shard=${MUTATE_SHARD:-1}
shards=${MUTATE_SHARDS:-1}
scope=${MUTATE_SCOPE:-all}
base=${MUTATE_BASE:-}
baseline=scripts/mutation-baseline.tsv
declaration_only_files=scripts/mutation-declaration-only-files.txt
results=build/mutation
pest=scripts/pest-with-bounded-filter.php

if ! [[ $shard =~ ^[1-9][0-9]*$ && $shards =~ ^[1-9][0-9]*$ ]] || (( shard > shards )); then
  echo '::error::The mutation shard must be between 1 and the shard count.'
  exit 1
fi

# Even an ignore on an executable line can hide an untested mutant.
ignore_status=0
git grep -nF -e '@pest-mutate-ignore' -- src/ || ignore_status=$?
case "$ignore_status" in
  0) echo '::error::Mutation ignore annotations are forbidden in src/.'; exit 1 ;;
  1) ;;
  *) exit "$ignore_status" ;;
esac

mkdir -p "$results"
scores=$results/scores.tsv
: > "$scores"
temporary=$(mktemp -d)
trap 'rm -rf "$temporary"' EXIT
previous=$temporary/baseline.tsv
: > "$previous"
if [[ -n "$base" && ! "$base" =~ ^0+$ ]]; then
  git cat-file -e "$base^{commit}"
  if git cat-file -e "$base:$baseline" 2>/dev/null; then
    # Keep a marker even if the last exception and every comment were removed.
    printf '# Baseline exists on the target branch.\n' > "$previous"
    git show "$base:$baseline" >> "$previous"
  fi
fi

case "$scope" in
  all) files=$(git ls-files 'src/*.php') ;;
  changed)
    changed=$(git diff --name-only "$base...HEAD")
    # Anything that can change scores for untouched classes needs a full sweep.
    if grep -qE '^(tests/|scripts/|resources/|bin/|composer\.(json|lock)$|phpunit\.xml$|\.github/workflows/ci\.yml$)' <<< "$changed"; then
      files=$(git ls-files 'src/*.php')
    else
      files=$(git diff --name-only --diff-filter=ACMR "$base...HEAD" -- 'src/*.php')
    fi
    ;;
  *) echo "::error::Unknown mutation scope: $scope"; exit 1 ;;
esac

while IFS=$'\t' read -r source _; do
  if [[ $source == src/* && ! -f $source ]]; then
    echo "::error file=$source::Remove the mutation baseline entry for this deleted file."
    exit 1
  fi
done < "$baseline"

# Deal the largest files across the shards first to balance the mutation work.
ordered=$(while IFS= read -r file; do
  if [[ -n $file ]]; then
    printf '%s\t%s\n' "$(wc -l < "$file")" "$file"
  fi
done <<< "$files" | LC_ALL=C sort -rn -k1,1 | cut -f2)

# The unmodified suite must pass in the same kind of process as a mutant.
work=$(awk -v shard="$shard" -v shards="$shards" 'NF && (NR - 1) % shards == shard - 1' <<< "$ordered")
if [[ -n $work ]]; then
  unchanged="$PWD/${work%%$'\n'*}"
  if ! MUTATION_TEMP_DIRECTORY="$temporary" IS_MUTATION_BASELINE=1 PEST_MUTATION_TESTING="$unchanged" PEST_MUTATION_FILE="$unchanged" \
    "$pest" --processes=2 --compact --order-by=reverse --fail-on-empty-test-suite 2>&1 | tee "$results/unchanged.log"; then
    echo '::error::The unmodified suite failed in a mutant process. The mutation scores would be invalid.'
    exit 1
  fi
fi

list_shared_app_files() {
  (cd vendor/orchestra/testbench-core/laravel && find config database/migrations | LC_ALL=C sort)
}

failed=0
while IFS= read -r file; do
  if [[ -z $file ]]; then
    continue
  fi

  echo "::group::Mutate $file"
  log=$results/${file//\//_}.log
  run_log=$temporary/mutant-processes.log
  : > "$run_log"
  shared_app_files=$(list_shared_app_files)
  class_temporary=$(mktemp -d "$temporary/class.XXXXXX")
  status=0
  MUTATION_TEMP_DIRECTORY="$class_temporary" MUTANT_RUN_LOG="$run_log" "$pest" --mutate --path="$file" --parallel --processes=2 --compact \
    --fail-on-empty-test-suite 2>&1 | tee "$log" || status=$?
  rm -rf "$class_temporary"
  echo '::endgroup::'

  plain=$(sed $'s/\x1b\\[[0-9;]*m//g' "$log")
  counts=$(awk '/^[[:space:]]*Mutations:/ {
    for (field = 3; field <= NF; field += 2) {
      outcome = $field
      sub(/,$/, "", outcome)
      counts[outcome] += $(field - 1)
    }
    print counts["tested"] + 0, counts["tested"] + counts["untested"] + counts["timeout"],
      counts["tested"] + counts["untested"] + counts["timeout"] + counts["uncovered"],
      counts["pending"] + 0, counts["timeout"] + 0
  }' <<< "$plain")
  started=$(grep -c '^started$' "$run_log" || true)
  empty=$(grep -c '^empty$' "$run_log" || true)

  if (( status != 0 )) || [[ $(list_shared_app_files) != "$shared_app_files" ]]; then
    echo "::error file=$file::Pest failed or a mutant left files in the shared Testbench app."
  elif [[ $counts == '0 0 0 0 0' ]] && grep -q 'No mutations created\.' <<< "$plain"; then
    printf '%s\t0\t0\t0\n' "$file" >> "$scores"
    continue
  elif [[ -n $counts && $counts != *$'\n'* ]]; then
    read -r killed attempted total pending timeouts <<< "$counts"
    if (( total > 0 && pending == 0 && empty == 0 && started == attempted )); then
      printf '%s\t%s\t%s\t%s\n' "$file" "$killed" "$total" "$timeouts" >> "$scores"
      continue
    fi
    echo "::error file=$file::Invalid mutation result ($started started, $attempted expected, $empty empty, $pending pending)."
  else
    echo "::error file=$file::Pest did not report a complete mutation result."
  fi
  failed=1
done <<< "$work"

LC_ALL=C awk -f scripts/check-mutation-scores.awk "$previous" "$baseline" "$declaration_only_files" "$scores" \
  | tee -a "${GITHUB_STEP_SUMMARY:-/dev/null}" || failed=1
exit "$failed"
