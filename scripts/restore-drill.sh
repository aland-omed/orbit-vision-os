#!/usr/bin/env bash
# make restore-drill: restores the latest backup into a NEW database orbit_restore_drill_<ts> and a temp
# directory, then verifies table row counts and content fingerprints against the live database, and
# file hashes against the manifest. Never writes to `orbit` or the real storage. The only database it
# drops is the drill database it created itself, by exact name (keep it with DRILL_KEEP=1).
# Tables that changed in the live database since the backup are reported as drift; drift fails the
# drill unless DRILL_ALLOW_DRIFT=1 (the app writes while it runs). Env: PG_CONTAINER, BACKUP_DB, BACKUP_DIR.
set -uo pipefail
cd "$(dirname "$0")/.."
ROOT="$(pwd -P)"
PGC="${PG_CONTAINER:-orbit-postgres-1}"
LIVE="${BACKUP_DB:-orbit}"
BACKUPS="$ROOT/storage/app/private/backups"
# Newest backup made by scripts/backup.sh: only folders with a MANIFEST.txt count (older ad-hoc
# step backups have none), ordered by the manifest's modification time.
SRC="${BACKUP_DIR:-$(ls -1t "$BACKUPS"/*/MANIFEST.txt 2>/dev/null | head -n1 | xargs -I{} dirname {})}"
SRC="${SRC%/}"
[ -n "$SRC" ] && [ -f "$SRC/MANIFEST.txt" ] || { echo "drill: no backup found (make backup)" >&2; exit 1; }
TS="$(date -u +%Y%m%d_%H%M%S)"
DRILL="orbit_restore_drill_$TS"
TMP="$(mktemp -d "${TMPDIR:-/tmp}/orbit-restore-drill.XXXXXX")"
fail=0
pass() { printf '  ok    %s\n' "$1"; }
bad() { printf '  FAIL  %s\n' "$1"; fail=1; }
psqlc() { docker exec -i "$PGC" psql -U postgres -v ON_ERROR_STOP=1 -tA "$@"; }
created=0
cleanup() {
  rm -rf "$TMP"
  if [ "$created" = 1 ] && [ "${DRILL_KEEP:-0}" != 1 ] && [[ "$DRILL" == orbit_restore_drill_* ]]; then
    psqlc -d postgres -c "drop database if exists \"$DRILL\" with (force)" >/dev/null 2>&1 && echo "drill: dropped $DRILL"
  fi
}
trap cleanup EXIT

echo "restore drill $(date -u +%Y-%m-%dT%H:%M:%SZ)"
echo "backup   $(basename "$SRC")  ($(grep -E '^(database|postgres)=' "$SRC/MANIFEST.txt" | tr '\n' ' '))"
echo "target   database $DRILL and a temp directory; live database $LIVE and real storage are read only"

section() { awk -v s="[$1]" '$0==s{f=1;next} /^\[/{f=0} f' "$SRC/MANIFEST.txt"; }

echo "artifacts"
while read -r sha name; do
  [ -z "$name" ] && continue
  got="$(shasum -a 256 "$SRC/$name" | awk '{print $1}')"
  [ "$got" = "$sha" ] && pass "sha256 $name" || bad "sha256 mismatch $name"
done < <(section artifacts)

echo "database restore"
if psqlc -d postgres -c "create database \"$DRILL\"" >/dev/null; then created=1; else bad "cannot create $DRILL"; exit 1; fi
psqlc -d "$DRILL" -c "create extension if not exists vector" >/dev/null 2>&1
if docker exec -i "$PGC" pg_restore -U postgres -d "$DRILL" --no-owner --exit-on-error < "$SRC/db.dump" >"$TMP/restore.log" 2>&1; then
  pass "pg_restore into $DRILL"
else
  bad "pg_restore failed (last lines follow)"; tail -n 5 "$TMP/restore.log"
fi

FP_SQL="select quote_ident(table_schema)||'.'||quote_ident(table_name),
  (xpath('/row/c/text()', query_to_xml(format('select count(*) as c from %I.%I', table_schema, table_name), false, true, '')))[1]::text,
  (xpath('/row/h/text()', query_to_xml(format('select md5(coalesce(string_agg(t::text, ''|'' order by t::text), '''')) as h from %I.%I t', table_schema, table_name), false, true, '')))[1]::text
  from information_schema.tables where table_type='BASE TABLE' and table_schema not in ('pg_catalog','information_schema') order by 1"
echo "table fingerprints (superuser read; row-level security does not hide rows)"
psqlc -d "$DRILL" -F '|' -c "$FP_SQL" > "$TMP/restored.fp" 2>"$TMP/fp.err" || bad "fingerprint of restored database failed: $(head -c 200 "$TMP/fp.err")"
psqlc -d "$LIVE" -F '|' -c "$FP_SQL" > "$TMP/live.fp" 2>"$TMP/fp.err" || bad "fingerprint of live database failed: $(head -c 200 "$TMP/fp.err")"
tables="$(wc -l < "$TMP/restored.fp" | tr -d ' ')"; rows=0; same=0; drift=0
while IFS='|' read -r t c h; do
  rows=$((rows + c))
  l="$(awk -F'|' -v t="$t" '$1==t' "$TMP/live.fp")"
  if [ "$l" = "$t|$c|$h" ]; then same=$((same + 1)); else
    drift=$((drift + 1)); printf '  DRIFT %s restored rows=%s, live rows=%s\n' "$t" "$c" "$(echo "${l:-|missing}" | awk -F'|' '{print $2}')"
  fi
done < "$TMP/restored.fp"
live_tables="$(wc -l < "$TMP/live.fp" | tr -d ' ')"
echo "  tables restored=$tables live=$live_tables, rows restored=$rows, identical=$same, changed since backup=$drift"
if [ "$tables" -gt 0 ]; then pass "restored database has $tables tables"; else bad "no tables restored"; fi
if [ "$drift" -gt 0 ]; then
  if [ "${DRILL_ALLOW_DRIFT:-0}" = 1 ]; then pass "drift allowed by DRILL_ALLOW_DRIFT=1 (live data changed after the backup)"
  else bad "tables differ from live (rerun right after make backup, or DRILL_ALLOW_DRIFT=1)"; fi
else
  pass "every table count and fingerprint equals live"
fi
rls="$(psqlc -d "$DRILL" -c "select count(*) from pg_class where relrowsecurity" 2>/dev/null)"
rls_live="$(psqlc -d "$LIVE" -c "select count(*) from pg_class where relrowsecurity" 2>/dev/null)"
if [ "$rls" = "$rls_live" ]; then pass "row-level security enabled on $rls tables, as live"; else bad "row-level security tables: restored $rls, live $rls_live"; fi

echo "files"
mkdir -p "$TMP/files"
if tar -C "$TMP/files" -xzf "$SRC/files.tar.gz"; then pass "extracted files.tar.gz to a temp directory"; else bad "tar extract failed"; fi
n=0; badn=0
while read -r sha path; do
  [ -z "$path" ] && continue
  n=$((n + 1))
  got="$(shasum -a 256 "$TMP/files/$path" 2>/dev/null | awk '{print $1}')"
  [ "$got" = "$sha" ] || { badn=$((badn + 1)); printf '  FAIL  hash %s\n' "$path"; }
done < <(section files | sed -E 's/^([0-9a-f]{64}) [ *]/\1 /')
extra="$(cd "$TMP/files" && find . -type f | wc -l | tr -d ' ')"
if [ "$badn" -eq 0 ]; then pass "$n files match the manifest sha256 ($extra files in the archive)"; else bad "$badn of $n files differ from the manifest"; fi

echo
if [ "$fail" -ne 0 ]; then echo "restore drill: FAILED"; exit 1; fi
echo "restore drill: OK  backup=$(basename "$SRC") database=$DRILL tables=$tables rows=$rows files=$n"
