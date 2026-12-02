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
# On an interrupt, leaves nothing behind: the command's process group, children included, gets
# TERM, then KILL if it outlives TERM by ten seconds; the watchdog's group gets TERM.
stop() {
  if [[ -n "$watchdog_pid" ]]; then kill -TERM -- "-$watchdog_pid" 2> /dev/null || true; fi
  if [[ -n "$command_pid" ]] && kill -TERM -- "-$command_pid" 2> /dev/null; then
    for ((tenth = 0; tenth < 100; tenth++)); do
      kill -0 -- "-$command_pid" 2> /dev/null || return 0
      sleep 0.1
    done
    kill -KILL -- "-$command_pid" 2> /dev/null || true
  fi
}
# Cleanup ignores further signals: GitHub cancels a job with INT and then TERM a few seconds
# later, and a TERM that exits from within the cleanup would skip the KILL that follows it.
trap 'trap "" HUP INT TERM; stop; rm -f "$marker"' EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM
for ((attempt = 1; ; attempt++)); do
  : > "$marker"
  # Job control gives each background job its own process group, so a timeout reaches what the
  # command started, such as docker's buildx plugin, and not only the command itself. It is on
  # only while the jobs start, and the script's own stderr goes nowhere meanwhile, so bash prints
  # no job status line even for a command that ends at once; the command keeps the real stderr,
  # saved on descriptor 9, which the command therefore does not inherit from the caller. The
  # redirections hold for the braces alone, so they end with them on every path.
  # Without it a background job reads /dev/null; with it the job would read the caller's input,
  # or stop on a terminal read, so the command is given /dev/null explicitly.
  {
    set -m
    "$@" < /dev/null 2>&9 9>&- &
    command_pid=$!
    # When time is up, the watchdog marks the attempt and, if the command itself is still there,
    # sends TERM to its group. It sends KILL if the group outlives TERM by a minute. Its output
    # goes nowhere, so a leftover sleep never holds the caller's pipes open.
    (
      sleep "$seconds"
      printf 'fired\n' > "$marker"
      if ! kill -0 "$command_pid" 2> /dev/null || ! kill -TERM -- "-$command_pid" 2> /dev/null; then
        printf 'missed\n' >> "$marker"
        exit 0
      fi
      printf 'killed\n' >> "$marker"
      for ((second = 0; second < 60; second++)); do
        kill -0 -- "-$command_pid" 2> /dev/null || exit 0
        sleep 1
      done
      kill -KILL -- "-$command_pid" 2> /dev/null || true
    ) < /dev/null > /dev/null 2>&1 9>&- &
    watchdog_pid=$!
    set +m
  } 9>&2 2> /dev/null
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
  # A command that succeeded or failed on its own as the time ran out was not stopped. One that
  # fails on its own in the instant before the watchdog's TERM, while bash has not yet reaped
  # it, still counts as stopped: its status cannot tell a failure from a TERM it handled.
  if ((status == 0)); then
    # Helpers a successful command left running, such as a daemon, are its business.
    command_pid=
    watchdog_pid=
    exit 0
  fi
  if ! grep -qx killed "$marker"; then
    # A failed command's leftovers would hold the caller's pipes open: the EXIT trap stops its
    # group. A group already gone is forgotten at once, so its number, free for reuse, is never
    # signalled.
    watchdog_pid=
    kill -0 -- "-$command_pid" 2> /dev/null || command_pid=
    exit "$status"
  fi
  command_pid=
  watchdog_pid=
  printf 'attempt %d of %d timed out after %ds\n' "$attempt" "$attempts" "$seconds" >&2
  if ((attempt == attempts)); then
    exit 124
  fi
done
