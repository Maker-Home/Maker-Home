#!/usr/bin/env bash
# The nightly run: every test set of the project, one after the other, none stopping the rest, on whatever
# the checkout holds. Each set's output goes to a file of its own under the log folder, and a summary,
# one line a set with its last line and its minutes, is written beside them as latest.txt and printed.
# A machine's scheduler (cron) runs it on the development host; docs/codingStandards.md, How tests are run.
#   dev/nightlyTests.sh [log folder]      default: $HOME/makerhome-nightly
set -u
root="$(cd "$(dirname "$0")/.." && pwd)"
logs="${1:-$HOME/makerhome-nightly}"
stamp="$(date +%Y%m%d-%H%M)"
dir="$logs/$stamp"
mkdir -p "$dir"
summary="$dir/summary.txt"
cd "$root" || exit 1

run() {
    local name="$1"; shift
    local file="$dir/$name.log" start end last
    start=$(date +%s)
    "$@" >"$file" 2>&1
    end=$(date +%s)
    last=$(sed 's/\x1b\[[0-9;]*m//g' "$file" | grep -E '^(Tests:|OK|mh |ok |FAIL|The stage)' | tail -1 | cut -c1-160)
    [ -n "$last" ] || last=$(grep -v '^\s*$' "$file" | tail -1 | cut -c1-160)
    printf '%-14s %4d min  %s\n' "$name" $(( (end - start + 30) / 60 )) "$last" >>"$summary"
    # Each test that failed, on a line of its own under the set: the names the runs list at their end.
    sed 's/\x1b\[[0-9;]*m//g' "$file" | grep -E '^  Tests\\|^[0-9]+\) Tests\\' | sed -E 's/^[0-9]+\) /  /; s/ \(server.*//' | sort -u >>"$summary"
}

{
    echo "nightly $stamp on $(git -C "$root" rev-parse --short HEAD) ($(git -C "$root" status --short | wc -l) files uncommitted)"
} >"$summary"
run lint      ./mh lint
run phpunit   ./mh test phpunit
run slow      ./mh test phpunit integration --group slow
run longRun   ./mh test phpunit integration --group longRun
run races     ./mh test phpunit integration --group races
run rules     ./mh test rules
run go        ./mh test go
run e2e       ./mh test e2e
ln -sfn "$dir" "$logs/latest"
cp "$summary" "$logs/latest.txt"
cat "$summary"
