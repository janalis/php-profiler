#!/usr/bin/env bash
# The development tooling is PHP, shell and Makefile commands: no Python script, no python
# or pip command, and no Dependabot pip ecosystem. Historical records keep their original wording: the validation history,
# the changelog, the audited mutation equivalence record, and one receipt row.
set -euo pipefail
cd "$(dirname "$0")/.."
status=0
files=$(git ls-files '*.py' '*.pyi' 'requirements*.txt')
if [[ -n "$files" ]]; then
  printf 'Python files are tracked:\n%s\n' "$files" >&2
  status=1
fi
# Bracket expressions, not \b: git grep -E does not support word boundaries everywhere.
word='[^[:alnum:]_]'
matches=$(git grep -nIE "(^|$word)python3?($word|\$)|[[:alnum:]_]\.py($word|\$)|(^|$word)pip3? install|package-ecosystem:[[:space:]]*[\"']?pip[\"']?($word|\$)" -- . \
  ':!docs/validation-history.md' ':!CHANGELOG.md' ':!docs/mutation-equivalence.md' ':!scripts/check-tooling.sh' \
  | grep -vF 'target/minit-startup-audit/python-main.log' || true)
if [[ -n "$matches" ]]; then
  printf 'Python commands or paths remain:\n%s\n' "$matches" >&2
  status=1
fi
# A package mirror can stall with no output: every apt-get command that reaches the network in a
# workflow runs under retry-timeout.sh, each attempt long enough for a slow link since apt keeps
# what an attempt fetched, and as root, so that its timeout can stop apt itself and not only sudo.
# An install outside it is one from the downloaded cache alone. Lines continued with a backslash
# are joined, each command of a line counts on its own, and options may come anywhere.
# A tracked file deleted from the working tree is skipped, as git grep would; /dev/null stands
# in for the files when there are none, so awk never reads its input. The list is read in full
# first, so that a failure to list stops the check rather than passing it empty, and unquoted,
# so that a name with a quote, a backslash or a tab is checked as it is.
listed=$(git ls-files -z .github/workflows | tr '\0' '\n')
workflows=()
while IFS= read -r workflow; do
  if [[ -n "$workflow" && -f "$workflow" ]]; then workflows+=("$workflow"); fi
done <<< "$listed"
# A file that ends inside a continued command has it checked as it stands.
# shellcheck disable=SC2016 # The awk program's $ are awk's own.
matches=$(awk '
    function check(text, file, line,    original, count, commands, i, command, words) {
      original = text
      sub(/^[[:space:]]*(-[[:space:]]*)?run:/, "", text)
      count = split(text, commands, /&&|\|\||;|\||&/)
      for (i = 1; i <= count; i++) {
        command = commands[i]
        if (command !~ /apt-get/) continue
        words = command
        sub(/.*apt-get/, "", words)
        if (words !~ /(^|[[:space:]])(update|install|upgrade|dist-upgrade|full-upgrade|dselect-upgrade|build-dep|source|download|satisfy|changelog)([[:space:]]|$)/) continue
        if (command ~ /^[[:space:]]*sudo[[:space:]]+scripts\/retry-timeout\.sh[[:space:]]+[0-9]+[[:space:]]+[0-9]+[[:space:]]+apt-get[[:space:]]/) continue
        if (words ~ /(^|[[:space:]])install([[:space:]]|$)/ && words ~ /(^|[[:space:]])--no-download([[:space:]]|$)/) continue
        print file ":" line ": " original
        return
      }
    }
    FNR == 1 {
      if (joined != "") check(joined, file, start)
      joined = ""
      file = FILENAME
    }
    {
      if (joined == "") start = FNR
      text = joined $0
      if (text ~ /\\$/) {
        joined = substr(text, 1, length(text) - 1) " "
        next
      }
      joined = ""
      check(text, file, start)
    }
    END { if (joined != "") check(joined, file, start) }' /dev/null ${workflows[@]+"${workflows[@]}"})
if [[ -n "$matches" ]]; then
  printf 'apt-get reaches the network without sudo retry-timeout.sh:\n%s\n' "$matches" >&2
  status=1
fi
exit "$status"
