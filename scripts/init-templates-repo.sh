#!/usr/bin/env bash
# make templates-repo: creates services/templates-repo as its own git repository from the tracked
# seed in services/templates-seed, once. An existing repository is left untouched; its history
# belongs to template tasks and human merges.
set -euo pipefail
cd "$(dirname "$0")/.."
repo=services/templates-repo
if git -C "$repo" rev-parse --verify --quiet HEAD >/dev/null 2>&1; then
  if [ "${SYNC:-0}" != "1" ]; then
    echo "exists  $repo at $(git -C "$repo" rev-parse --short HEAD) (SYNC=1 adds seed changes as a new commit)"
    exit 0
  fi
  # SYNC=1: copy the tracked seed over the repository and record the difference as ONE NEW commit.
  # History is never rewritten or deleted. A dirty working tree is refused so nothing is mixed in.
  if [ -n "$(git -C "$repo" status --porcelain)" ]; then
    echo "refused $repo has uncommitted changes; commit or discard them first" >&2
    exit 1
  fi
  cp -R services/templates-seed/. "$repo/templates/"
  rm -f "$repo/templates/README.md"
  cp services/templates-seed/README.md "$repo/README.md"
  git -C "$repo" add -A
  if git -C "$repo" diff --cached --quiet; then
    echo "synced  $repo already matches the seed at $(git -C "$repo" rev-parse --short HEAD)"
    exit 0
  fi
  git -C "$repo" -c user.name="Orbit Templates" -c user.email="templates@orbit.test" -c commit.gpgsign=false commit -q -m "${SYNC_MESSAGE:-Sync starter templates from services/templates-seed}"
  echo "synced  $repo at $(git -C "$repo" rev-parse HEAD)"
  exit 0
fi
# A half-finished earlier run (git init without a commit) is completed, not trusted.
mkdir -p "$repo/templates"
cp -R services/templates-seed/. "$repo/templates/"
mv "$repo/templates/README.md" "$repo/README.md"
[ -d "$repo/.git" ] || git -C "$repo" init -q -b main
git -C "$repo" add -A
git -C "$repo" -c user.name="Orbit Templates" -c user.email="templates@orbit.test" -c commit.gpgsign=false commit -q -m "Seed templates from services/templates-seed"
echo "created $repo at $(git -C "$repo" rev-parse --short HEAD)"
