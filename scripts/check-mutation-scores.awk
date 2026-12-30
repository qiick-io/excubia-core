# Check exact killed/total ratios. Pest's displayed score credits timeouts and rounds.
BEGIN {
  FS = "\t"
  minimum = 95
  source_path_pattern = "^src/[A-Za-z0-9_/]+\\.php$"
  print "| Source file | Score | Killed | Total | Timeouts |"
  print "| --- | ---: | ---: | ---: | ---: |"
}

FILENAME == ARGV[1] {
  has_previous = 1
  if ($0 !~ /^#/) {
    previous_killed[$1] = $2
    previous_total[$1] = $3
  }
  next
}

FILENAME == ARGV[2] {
  if ($0 ~ /^#/) {
    next
  }
  if (NF != 3 || $1 !~ source_path_pattern || $2 !~ /^[0-9]+$/ || $3 !~ /^[1-9][0-9]*$/ || 100 * $2 >= minimum * $3 || ($1 in baseline_total)) {
    print "::error::Invalid or duplicate mutation baseline row: " $0 > "/dev/stderr"
    failed = 1
    next
  }
  if (has_previous && (!($1 in previous_total) || $2 * previous_total[$1] < previous_killed[$1] * $3)) {
    print "::error file=" $1 "::The mutation baseline cannot add classes or lower their scores." > "/dev/stderr"
    failed = 1
  }
  baseline_killed[$1] = $2
  baseline_total[$1] = $3
  next
}

FILENAME == ARGV[3] {
  if ($0 !~ /^#/ && NF) {
    if (NF != 1 || $1 !~ source_path_pattern || ($1 in declaration_only)) {
      print "::error::Invalid or duplicate declaration-only path: " $0 > "/dev/stderr"
      failed = 1
    } else {
      declaration_only[$1] = 1
    }
  }
  next
}

{
  if (NF != 4 || $4 !~ /^[0-9]+$/ || $2 + $4 > $3) {
    print "::error file=" $1 "::Invalid mutation score row: " $0 > "/dev/stderr"
    failed = 1
    next
  }
  if ($3 == 0) {
    printf "| `%s` | No mutations | 0 | 0 | 0 |\n", $1
    if ($2 != 0 || !($1 in declaration_only)) {
      print "::error file=" $1 "::Only listed declaration-only files may have no mutations." > "/dev/stderr"
      failed = 1
    }
  } else {
    printf "| `%s` | %.2f%% | %d | %d | %d |\n", $1, 100 * $2 / $3, $2, $3, $4
  }

  if ($3 == 0 || 100 * $2 >= minimum * $3) {
    if ($1 in baseline_total) {
      print "::error file=" $1 "::Remove the stale mutation baseline entry." > "/dev/stderr"
      failed = 1
    }
  } else if (!($1 in baseline_total) || $2 * baseline_total[$1] < baseline_killed[$1] * $3) {
    # ponytail: Allow a one-kill gap only for one collector subprocess timeout
    # at the baseline total (actions/runs/52668416492). Remove it when more
    # subprocess headroom eliminates the timeout, the collector is split, or it reaches 95%.
    # Raw kills drive the displayed score, the 95% threshold and floor increases.
    if ($1 == "src/Laravel/RuntimeCollectorService.php" && $4 == 1 && $3 == baseline_total[$1] && $2 + 1 == baseline_killed[$1]) {
      print "::notice file=" $1 "::Applied the one-mutant timeout allowance to the baseline check." > "/dev/stderr"
      next
    }
    printf "::error file=%s::Mutation score %.2f%% is below its required score.\n", $1, 100 * $2 / $3 > "/dev/stderr"
    failed = 1
  } else if ($2 * baseline_total[$1] > baseline_killed[$1] * $3) {
    printf "::error file=%s::Raise the mutation baseline to %d/%d (%.2f%%).\n", $1, $2, $3, 100 * $2 / $3 > "/dev/stderr"
    failed = 1
  }
}

END { exit (failed ? 1 : 0) }
