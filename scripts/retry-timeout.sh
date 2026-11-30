#!/usr/bin/env bash
# Runs a command, killing it after <seconds> and running it again, <attempts> times at most, when
# it times out. For network-bound CI steps, such as image builds whose package mirror can stall
# with no output: a stalled attempt is retried instead of holding the job until GitHub's
# six-hour limit. Any other failure is returned at once.
set -euo pipefail
if (($# < 3)) || [[ ! "$1" =~ ^[1-9][0-9]*$ || ! "$2" =~ ^[1-9][0-9]*$ ]]; then
  printf 'usage: retry-timeout.sh <attempts> <seconds> <command> [argument...]\n' >&2
  exit 2
fi
attempts=$1
seconds=$2
shift 2
for ((attempt = 1; ; attempt++)); do
  status=0
  timeout --kill-after=60 "$seconds" "$@" || status=$?
  if ((status == 0)); then
    exit 0
  fi
  # timeout exits 124 after TERM, or 137 when --kill-after had to KILL the command.
  if ((status != 124 && status != 137)); then
    exit "$status"
  fi
  printf 'attempt %d of %d timed out after %ds\n' "$attempt" "$attempts" "$seconds" >&2
  if ((attempt == attempts)); then
    exit "$status"
  fi
done
