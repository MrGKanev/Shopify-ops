#!/usr/bin/env bash
# Local replacement for the GitHub Actions gate (hosted minutes are metered).
#   scripts/ci-local.sh               install, tests (parallel), Redis test, static analysis, Pint
#   scripts/ci-local.sh --no-comment  do not post the result on the commit
# Stops at the first failure. When every step passed, the result is posted as a
# comment on HEAD (see `report` below). The Redis digest test needs Docker and
# is skipped, and said so, when the Docker daemon is not running.
set -uo pipefail
cd "$(dirname "$0")/.."

comment=1
for arg in "$@"; do [ "$arg" = "--no-comment" ] && comment=0; done

table="| Step | Result |
| --- | --- |
"
skipped_note=""
t_all=$(date +%s)

step() { # step <label> <command...>
  label=$1
  shift
  printf '\n==> %s\n' "$label"
  t0=$(date +%s)
  if ! "$@"; then
    echo "FAILED: $label" >&2
    exit 1
  fi
  table="${table}| ${label} | passed ($(($(date +%s) - t0))s) |
"
}
skip() { # skip <label> <reason>
  printf '\n==> %s: skipped (%s)\n' "$1" "$2"
  table="${table}| $1 | skipped: $2 |
"
  skipped_note=" Some steps were skipped on this machine."
}

[ -f .env ] || touch .env
step "PHP $(php -r 'echo PHP_VERSION;')" php -v
step "composer install" composer install --no-interaction --prefer-dist --optimize-autoloader
step "tests (parallel)" composer test
if docker info >/dev/null 2>&1; then
  step "Redis digest test" composer test:redis
else
  skip "Redis digest test" "Docker is not running"
fi
step "static analysis" composer analyse
step "Pint" vendor/bin/pint --test --parallel

total=$(($(date +%s) - t_all))
printf '\nAll steps passed in %ss.\n' "$total"

# --- Report: a commit comment when every step ran and passed ---------------------------------
# Posted only when the tree is clean, HEAD is on the remote, `gh` works and --no-comment is absent.
# Steps that could not run on this machine are listed as skipped, never as passed.
report() {
  [ "$comment" = 1 ] || return 0
  command -v gh >/dev/null 2>&1 || { echo "(no gh: result not posted)"; return 0; }
  [ -z "$(git status --porcelain)" ] || { echo "(tree is dirty: result not posted)"; return 0; }
  sha=$(git rev-parse HEAD)
  [ -n "$(git branch -r --contains "$sha" 2>/dev/null)" ] || { echo "(HEAD is not pushed: result not posted)"; return 0; }
  repo=$(gh repo view --json nameWithOwner -q .nameWithOwner 2>/dev/null) || { echo "(no repository: result not posted)"; return 0; }
  body="### Local checks passed (\`$(printf %.7s "$sha")\`)

${table}
Total ${total}s on $(uname -s) $(uname -m), $(date -u +%Y-%m-%dT%H:%MZ).${skipped_note}
Run locally with \`$0 $*\`; hosted CI is manual only."
  if gh api "repos/$repo/commits/$sha/comments" -f body="$body" >/dev/null 2>&1; then
    echo "(result posted as a comment on $(printf %.7s "$sha"))"
  else
    echo "(could not post the comment)"
  fi
}
report "$@"
