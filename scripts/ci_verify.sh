#!/usr/bin/env bash
# Run `scripts/migrate.php` with the same arguments, and make a failure
# self-reporting.
#
# CI logs live on a storage host that is not always reachable, so a red job used
# to say only "exit code 1". This wrapper prints the migrator's output, echoes it
# as a workflow command (which becomes a check-run annotation) and appends it to
# the step summary. The exit code is passed through unchanged.
#
# Usage (from the workflow): bash scripts/ci_verify.sh --schema --verify
set -o pipefail

output=$(php scripts/migrate.php "$@" 2>&1)
status=$?

printf '%s\n' "$output"

if [ $status -ne 0 ]; then
    # Workflow commands must be one line each.
    failed=$(printf '%s\n' "$output" | grep -E '^(FAILED:|ERROR|  - )' | head -10)
    [ -z "$failed" ] && failed=$(printf '%s\n' "$output" | tail -5)
    while IFS= read -r line; do
        [ -n "$line" ] && printf '::error title=migrate.php %s::%s\n' "$*" "$line"
    done <<< "$failed"
    {
        echo "### migrate.php $* failed (exit $status)"
        echo '```'
        printf '%s\n' "${failed:-$output}"
        echo '```'
    } >> "${GITHUB_STEP_SUMMARY:-/dev/null}"
fi

exit $status
