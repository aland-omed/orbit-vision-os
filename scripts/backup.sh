#!/usr/bin/env bash
# make backup: consistent Postgres dump (custom format) plus a tar of storage/app/orbit and
# storage/app/private, written to storage/app/private/backups/<UTC timestamp>/ with a sha256 manifest.
# Read only toward the database and storage. Prints no secrets.
# Env: BACKUP_KEEP (default 7), PG_CONTAINER (default orbit-postgres-1), BACKUP_DB (default orbit).
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT="$(pwd -P)"
KEEP="${BACKUP_KEEP:-7}"
PGC="${PG_CONTAINER:-orbit-postgres-1}"
DB="${BACKUP_DB:-orbit}"
BACKUPS="$ROOT/storage/app/private/backups"
TS="$(date -u +%Y%m%dT%H%M%SZ)"
DEST="$BACKUPS/$TS"

[[ "$KEEP" =~ ^[1-9][0-9]*$ ]] || { echo "backup: BACKUP_KEEP must be a positive integer" >&2; exit 2; }
docker exec "$PGC" pg_isready -U postgres -d "$DB" >/dev/null 2>&1 || { echo "backup: Postgres container $PGC is not ready (make up)" >&2; exit 1; }

umask 077
mkdir -p "$ROOT/storage/app/orbit" "$ROOT/storage/app/private"
mkdir -p "$BACKUPS"; chmod 700 "$BACKUPS"
mkdir "$DEST"; chmod 700 "$DEST"
ok=0
trap '[ "$ok" = 1 ] || { rm -rf "$DEST"; echo "backup: failed, partial backup removed" >&2; }' EXIT

echo "backup: dumping database $DB"
docker exec "$PGC" pg_dump -U postgres -d "$DB" -Fc > "$DEST/db.dump"
[ -s "$DEST/db.dump" ] || { echo "backup: empty dump" >&2; exit 1; }
docker exec -i "$PGC" pg_restore -l < "$DEST/db.dump" >/dev/null   # the dump must be readable

echo "backup: hashing files"
FILES="$DEST/.files.tmp"
( cd "$ROOT/storage/app" && find orbit private -type f -not -path 'private/backups/*' -print0 | sort -z \
    | xargs -0 shasum -a 256 ) > "$FILES"

echo "backup: archiving storage/app/orbit and storage/app/private (backups folder excluded)"
tar -C "$ROOT/storage/app" --exclude='private/backups' -czf "$DEST/files.tar.gz" orbit private

pgv="$(docker exec "$PGC" psql -U postgres -d "$DB" -tAc 'show server_version' | tr -d '[:space:]')"
{
  echo "# orbit-backup v1"
  echo "created=$TS"
  echo "database=$DB"
  echo "postgres=$pgv"
  echo "[artifacts]"
  ( cd "$DEST" && shasum -a 256 db.dump files.tar.gz )
  echo "[files]"
  cat "$FILES"
} > "$DEST/MANIFEST.txt"
rm -f "$FILES"
chmod 600 "$DEST"/*
ok=1

echo "backup: retention, keeping the newest $KEEP"
# Only directories directly under the backups folder whose names are timestamps are candidates.
count=0
for d in $(ls -1 "$BACKUPS" | grep -E '^[0-9]{8}T[0-9]{6}Z$' | sort -r); do
  count=$((count + 1))
  if [ "$count" -gt "$KEEP" ] && [ -d "$BACKUPS/$d" ] && [ ! -L "$BACKUPS/$d" ]; then
    rm -rf -- "${BACKUPS:?}/$d"; echo "  removed $d"
  fi
done

echo "backup: ok $DEST"
ls -l "$DEST" | awk 'NR>1 {printf "  %s %s %s\n", $1, $5, $NF}'
