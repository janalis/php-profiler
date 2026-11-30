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
command_pid=
watchdog_pid=
# Leaves nothing behind: the command's process group, children included, and the watchdog's.
stop() {
  if [[ -n "$command_pid" ]]; then kill -TERM -- "-$command_pid" 2> /dev/null || true; fi
  if [[ -n "$watchdog_pid" ]]; then kill -TERM -- "-$watchdog_pid" 2> /dev/null || true; fi
}
trap 'stop; rm -f "$marker"' EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM
for ((attempt = 1; ; attempt++)); do
  : > "$marker"
  # Job control gives each background job its own process group, so a timeout reaches what the
  # command started, such as docker's buildx plugin, and not only the command itself. It is off
  # again before the jobs end, so bash prints no job status lines.
  set -m
  "$@" &
  command_pid=$!
  # When time is up, the watchdog marks the attempt, sends TERM to the command's group and notes
  # whether anything was left to stop. It sends KILL if the group outlives TERM by a minute. Its
  # output goes nowhere, so a leftover sleep never holds the caller's pipes open.
  (
    sleep "$seconds"
    printf 'fired\n' > "$marker"
    if ! kill -TERM -- "-$command_pid" 2> /dev/null; then
      printf 'missed\n' >> "$marker"
      exit 0
    fi
    printf 'killed\n' >> "$marker"
    for ((second = 0; second < 60; second++)); do
      kill -0 -- "-$command_pid" 2> /dev/null || exit 0
      sleep 1
    done
    kill -KILL -- "-$command_pid" 2> /dev/null || true
  ) < /dev/null > /dev/null 2>&1 &
  watchdog_pid=$!
  set +m
  status=0
  wait "$command_pid" || status=$?
  # A watchdog that fired is left to finish, so the marker says whether it stopped the command
  # and no child survives the attempt; otherwise it is no longer needed.
  if [[ -s "$marker" ]]; then
    wait "$watchdog_pid" 2> /dev/null || true
  else
    kill -TERM -- "-$watchdog_pid" 2> /dev/null || true
    wait "$watchdog_pid" 2> /dev/null || true
  fi
  kill -TERM -- "-$command_pid" 2> /dev/null || true
  command_pid=
  watchdog_pid=
  # A command that succeeded or failed on its own as the time ran out was not stopped.
  if ((status == 0)) || ! grep -qx killed "$marker"; then
    exit "$status"
  fi
  printf 'attempt %d of %d timed out after %ds\n' "$attempt" "$attempts" "$seconds" >&2
  if ((attempt == attempts)); then
    exit 124
  fi
done
