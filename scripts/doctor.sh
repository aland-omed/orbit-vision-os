#!/usr/bin/env bash
# make doctor: verifies the local environment. Prints key names, never values.
# Exit 0 when every required check passes. Vendor keys needed only by live proofs are
# reported separately under "credentials" and do not fail the run unless DOCTOR_STRICT=1.
set -uo pipefail
cd "$(dirname "$0")/.."

fail=0
missing_creds=()
pass() { printf '  ok    %s\n' "$1"; }
bad() { printf '  FAIL  %s\n' "$1"; fail=1; }

compose() { if docker compose version >/dev/null 2>&1; then docker compose "$@"; else docker-compose "$@"; fi; }
DC=(-f docker/compose.yml --env-file .env)

get() { grep -E "^$2=" "$1" 2>/dev/null | head -n1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }

echo "Orbit Vision OS doctor — $(date -u +%Y-%m-%dT%H:%M:%SZ) — $(uname -sm)"

echo "toolchain"
php_v="$(php -r 'echo PHP_VERSION;' 2>/dev/null)"
[[ "$php_v" == 8.5.* ]] && pass "PHP $php_v" || bad "PHP 8.5 required, found '${php_v:-none}' (PATH order: see Makefile)"
node_v="$(node -v 2>/dev/null)"
[[ "$node_v" == v24.* ]] && pass "Node $node_v" || bad "Node 24 required, found '${node_v:-none}'"
composer --version >/dev/null 2>&1 && pass "Composer $(composer --version 2>/dev/null | awk '{print $3}')" || bad "Composer missing"
command -v overmind >/dev/null && pass "overmind $(overmind -v 2>/dev/null | awk '{print $NF}')" || bad "overmind missing (https://github.com/DarthSim/overmind#installation)"
command -v ffmpeg >/dev/null && pass "ffmpeg present" || bad "ffmpeg missing (install it with your package manager)"
php_mods="$(php -m 2>/dev/null)"
for ext in pdo_pgsql pcntl intl; do
  grep -qx "$ext" <<<"$php_mods" && pass "php ext $ext" || bad "php ext $ext missing"
done

echo "environment files"
for f in .env services/agent/.env services/render/.env; do
  [ -f "$f" ] && pass "$f present" || bad "$f missing (make env)"
done
for k in APP_KEY DB_PASSWORD DB_MIGRATOR_PASSWORD ORBIT_SERVICE_TOKEN ORBIT_CAPABILITY_JWT_SECRET REVERB_APP_KEY REVERB_APP_SECRET ORBIT_SESSIONS_DB_PASSWORD; do
  [ -n "$(get .env $k)" ] && pass ".env $k set" || bad ".env $k empty (make env)"
done
for f in services/agent/.env services/render/.env; do
  [ "$(get $f ORBIT_SERVICE_TOKEN)" = "$(get .env ORBIT_SERVICE_TOKEN)" ] && [ -n "$(get $f ORBIT_SERVICE_TOKEN)" ] \
    && pass "$f ORBIT_SERVICE_TOKEN matches .env" || bad "$f ORBIT_SERVICE_TOKEN missing or different from .env"
done

echo "docker services"
if docker info >/dev/null 2>&1; then
  pass "Docker running ($(docker info --format '{{.ServerVersion}}' 2>/dev/null), context $(docker context show 2>/dev/null))"
  if compose "${DC[@]}" exec -T postgres pg_isready -U postgres -d orbit >/dev/null 2>&1; then
    pass "Postgres reachable"
    pgv="$(compose "${DC[@]}" exec -T postgres psql -U postgres -d orbit -tAc 'select version()' 2>/dev/null | awk '{print $2}')"
    [[ "$pgv" == 17.* ]] && pass "PostgreSQL $pgv" || bad "PostgreSQL 17 expected, found '$pgv'"
    vec="$(compose "${DC[@]}" exec -T postgres psql -U postgres -d orbit -tAc "select extversion from pg_extension where extname='vector'" 2>/dev/null | tr -d '[:space:]')"
    [ -n "$vec" ] && pass "pgvector $vec in orbit" || bad "pgvector extension missing in orbit"
    for role in orbit_migrator orbit_app orbit_sessions; do
      r="$(compose "${DC[@]}" exec -T postgres psql -U postgres -d orbit -tAc "select rolsuper::int + rolbypassrls::int from pg_roles where rolname='$role'" 2>/dev/null | tr -d '[:space:]')"
      [ "$r" = "0" ] && pass "role $role exists without superuser or bypassrls" || bad "role $role missing or privileged"
    done
    # Logging in from the host through DB_PORT proves Laravel reaches the container and not
    # another local Postgres (a different server already listening on 5432, for example).
    db_port="$(get .env DB_PORT)"
    hostv="$(PGPASSWORD="$(get .env DB_PASSWORD)" psql -h 127.0.0.1 -p "$db_port" -U orbit_app -d orbit -tAc 'show server_version' 2>/dev/null | awk '{print $1}')"
    [[ "$hostv" == 17.* ]] && pass "orbit_app logs in from host on 127.0.0.1:$db_port (server $hostv)" \
      || bad "orbit_app cannot reach the container Postgres on 127.0.0.1:$db_port (got '${hostv:-no connection}')"
  else
    bad "Postgres not reachable (make up)"
  fi
  if [ "$(compose "${DC[@]}" exec -T redis redis-cli ping 2>/dev/null | tr -d '[:space:]')" = "PONG" ]; then
    pass "Redis reachable ($(compose "${DC[@]}" exec -T redis redis-server --version 2>/dev/null | awk '{print $3}'))"
  else
    bad "Redis not reachable (make up)"
  fi
else
  bad "Docker not running (start Docker Desktop, colima or the docker service)"
fi

echo "application"
[ -f vendor/autoload.php ] && pass "Laravel $(php artisan --version 2>/dev/null | awk '{print $3}')" || bad "vendor missing (composer install)"
for d in frontend services/agent services/render; do
  [ -d "$d/node_modules" ] && pass "$d dependencies installed" || bad "$d/node_modules missing (make setup)"
done

echo "render"
chromium="$(cd services/render 2>/dev/null && node -e "const {chromium}=require('playwright');const fs=require('fs');const p=chromium.executablePath();process.stdout.write(fs.existsSync(p)?p:'')" 2>/dev/null)"
[ -n "$chromium" ] && pass "Playwright Chromium installed" || bad "Playwright Chromium missing (make setup)"
for font in Inter Vazirmatn NotoNaskhArabic NotoSansArabic; do
  ls services/render/fonts/${font}* >/dev/null 2>&1 && pass "font $font present" || bad "font $font missing (make fonts)"
done

[ -d services/templates-repo/.git ] && pass "templates repo at $(git -C services/templates-repo rev-parse --short HEAD)" || bad "services/templates-repo missing (make templates-repo)"

echo "runtime (processes, health, migrations, disk, backup; warnings do not fail unless DOCTOR_STRICT_RUNTIME=1)"
rt_fail=0
warn() { printf '  WARN  %s\n' "$1"; rt_fail=1; }
token="$(get .env ORBIT_SERVICE_TOKEN)"
http_code() { curl -s -o /dev/null -m 4 -w '%{http_code}' ${2:+-H "Authorization: Bearer $2"} "$1" 2>/dev/null; }
agent_port="$(get services/agent/.env AGENT_PORT)"; agent_port="${agent_port:-4100}"
render_port="$(get services/render/.env RENDER_PORT)"; render_port="${render_port:-4200}"
app_url_port=8000
listening() { lsof -nP -iTCP:"$1" -sTCP:LISTEN >/dev/null 2>&1; }
for spec in "Laravel web|$app_url_port" "Reverb|8080" "agent service|$agent_port" "render service|$render_port"; do
  listening "${spec#*|}" && pass "up: ${spec%%|*} (port ${spec#*|})" || warn "not listening: ${spec%%|*} on port ${spec#*|} (make dev)"
done
for spec in "Horizon|artisan horizon" "scheduler|schedule:work"; do
  pgrep -f "${spec#*|}" >/dev/null 2>&1 && pass "process up: ${spec%%|*}" || warn "process not running: ${spec%%|*} (make dev)"
done
c="$(http_code "http://127.0.0.1:$app_url_port/up")"; [ "$c" = "200" ] && pass "Laravel /up 200" || warn "Laravel /up on :$app_url_port answered '${c:-none}'"
c="$(http_code "http://127.0.0.1:$agent_port/health" "$token")"; [ "$c" = "200" ] && pass "agent /health 200" || warn "agent /health on :$agent_port answered '${c:-none}'"
c="$(http_code "http://127.0.0.1:$render_port/health" "$token")"; [ "$c" = "200" ] && pass "render /health 200" || warn "render /health on :$render_port answered '${c:-none}'"
if [ -f vendor/autoload.php ]; then
  pend="$(php artisan migrate:status --database=pgsql_migrator --pending 2>&1)"
  if grep -qiE 'no pending|nothing to migrate' <<<"$pend"; then pass "no pending migrations"
  elif grep -qE 'Pending' <<<"$pend"; then warn "pending migrations: $(grep -c Pending <<<"$pend") (make migrate)"
  else warn "could not read migration status"; fi
fi
avail_kb="$(df -Pk . | awk 'NR==2{print $4}')"
if [ "${avail_kb:-0}" -ge 5242880 ]; then pass "disk free $((avail_kb / 1048576)) GB"; else warn "disk free only $((avail_kb / 1048576)) GB (need at least 5 GB)"; fi
latest="$(ls -1 storage/app/private/backups 2>/dev/null | grep -E '^[0-9]{8}T[0-9]{6}Z$' | sort | tail -n1)"
if [ -n "$latest" ]; then
  then_s="$(date -j -u -f '%Y%m%dT%H%M%SZ' "$latest" +%s 2>/dev/null || echo 0)"
  age_h=$(( ($(date +%s) - then_s) / 3600 ))
  if [ "$age_h" -le 48 ]; then pass "latest backup $latest (${age_h} h old)"; else warn "latest backup $latest is ${age_h} h old (make backup)"; fi
else
  warn "no backup yet (make backup)"
fi
[ "$rt_fail" -ne 0 ] && [ "${DOCTOR_STRICT_RUNTIME:-0}" = "1" ] && fail=1

echo "credentials (needed by live proofs; values never printed)"
for k in ANTHROPIC_API_KEY OPENAI_API_KEY CODEX_API_KEY; do
  if [ -n "$(get services/agent/.env $k)" ]; then pass "services/agent/.env $k set"; else
    printf '  MISSING  services/agent/.env %s\n' "$k"; missing_creds+=("$k")
  fi
done

echo
if [ "$fail" -ne 0 ]; then echo "doctor: FAILED"; exit 1; fi
if [ "${#missing_creds[@]}" -gt 0 ]; then
  echo "doctor: environment OK; missing credentials: ${missing_creds[*]} (live proofs will be blocked)"
  [ "${DOCTOR_STRICT:-0}" = "1" ] && exit 1
  exit 0
fi
echo "doctor: OK"
