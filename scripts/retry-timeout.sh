#!/usr/bin/env bash
# Runs a command, stopping it after <seconds> and running it again, <attempts> times at most, when
# it times out. For network-bound CI steps, such as image builds whose package mirror can stall
# with no output: a stalled attempt is retried instead of holding the job until GitHub's
# six-hour limit. Any other failure is returned at once. Pure bash: macOS has no timeout(1).
set -euo pipefail
if (($# < 3)) || [[ ! "$1" =~ ^[1-9][0-9]*$ || ! "$2" =~ ^[1-9][0-9]*$ ]]; then
  printf 'usage: retry-timeout.sh <attempts> <seconds> <command> [argument...]\n' >&2
  exit 2
fi
attempts=$1
seconds=$2
shift 2
marker=$(mktemp)
trap 'rm -f "$marker"' EXIT
for ((attempt = 1; ; attempt++)); do
  : > "$marker"
  "$@" &
  command_pid=$!
  # The watchdog records the timeout before it sends TERM, then KILL a minute later. Its output
  # goes nowhere, so a leftover sleep never holds the caller's pipes open.
  (
    sleep "$seconds"
    printf timeout > "$marker"
    kill -TERM "$command_pid" 2> /dev/null || exit 0
    sleep 60
    kill -KILL "$command_pid" 2> /dev/null || true
  ) < /dev/null > /dev/null 2>&1 &
  watchdog_pid=$!
  status=0
  wait "$command_pid" || status=$?
  kill "$watchdog_pid" 2> /dev/null || true
  wait "$watchdog_pid" 2> /dev/null || true
  # A command that succeeded as the watchdog fired still succeeded.
  if ((status == 0)) || [[ ! -s "$marker" ]]; then
    exit "$status"
  fi
  printf 'attempt %d of %d timed out after %ds\n' "$attempt" "$attempts" "$seconds" >&2
  if ((attempt == attempts)); then
    exit 124
  fi
done
