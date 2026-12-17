#!/usr/bin/env bash
# Creates .env files from their .env.example templates and fills locally generated secrets.
# Never overwrites a value that is already set. Never writes vendor API keys: add your own if you opt in to API mode.
# Prints key names only, never values.
set -euo pipefail
cd "$(dirname "$0")/.."

ROOT_ENV=.env
AGENT_ENV=services/agent/.env
RENDER_ENV=services/render/.env

for pair in ".env.example:$ROOT_ENV" "services/agent/.env.example:$AGENT_ENV" "services/render/.env.example:$RENDER_ENV"; do
  src="${pair%%:*}"; dst="${pair##*:}"
  if [ ! -f "$dst" ]; then
    cp "$src" "$dst"
    chmod 600 "$dst"
    echo "created $dst"
  fi
done

# get FILE KEY -> value (empty if unset)
get() { { grep -E "^$2=" "$1" 2>/dev/null || true; } | head -n1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }

# set_if_empty FILE KEY VALUE
set_if_empty() {
  local file="$1" key="$2" value="$3" current
  current="$(get "$file" "$key")"
  if [ -n "$current" ] && [ "$current" != "null" ]; then return 0; fi
  if grep -qE "^$key=" "$file"; then
    # value contains only [A-Za-z0-9:/@._-], safe for sed with | delimiter
    # Portable in-place edit (BSD and GNU sed differ on -i).
    sed -E "s|^$key=.*|$key=$value|" "$file" > "$file.tmp" && cat "$file.tmp" > "$file" && rm -f "$file.tmp"
  else
    printf '%s=%s\n' "$key" "$value" >>"$file"
  fi
  echo "generated $key in $file"
}

rand() { openssl rand -hex "${1:-32}"; }

# Shared service token: reuse whichever file already has one.
token="$(get "$ROOT_ENV" ORBIT_SERVICE_TOKEN)"
[ -z "$token" ] && token="$(get "$AGENT_ENV" ORBIT_SERVICE_TOKEN)"
[ -z "$token" ] && token="$(rand 32)"
for f in "$ROOT_ENV" "$AGENT_ENV" "$RENDER_ENV"; do set_if_empty "$f" ORBIT_SERVICE_TOKEN "$token"; done

set_if_empty "$ROOT_ENV" ORBIT_CAPABILITY_JWT_SECRET "$(rand 32)"
set_if_empty "$ROOT_ENV" DB_PASSWORD "$(rand 16)"
set_if_empty "$ROOT_ENV" DB_MIGRATOR_USERNAME orbit_migrator
set_if_empty "$ROOT_ENV" DB_MIGRATOR_PASSWORD "$(rand 16)"
set_if_empty "$ROOT_ENV" ORBIT_PG_SUPERUSER_PASSWORD "$(rand 16)"
set_if_empty "$ROOT_ENV" ORBIT_SESSIONS_DB_PASSWORD "$(rand 16)"
set_if_empty "$ROOT_ENV" REVERB_APP_ID "$((RANDOM * RANDOM % 900000 + 100000))"
set_if_empty "$ROOT_ENV" REVERB_APP_KEY "$(rand 10)"
set_if_empty "$ROOT_ENV" REVERB_APP_SECRET "$(rand 16)"

sessions_pw="$(get "$ROOT_ENV" ORBIT_SESSIONS_DB_PASSWORD)"
set_if_empty "$AGENT_ENV" SESSION_STORE_DATABASE_URL "postgres://orbit_sessions:${sessions_pw}@127.0.0.1:$(get "$ROOT_ENV" DB_PORT)/orbit"

if [ -z "$(get "$ROOT_ENV" APP_KEY)" ]; then
  php artisan key:generate --ansi --no-interaction >/dev/null
  echo "generated APP_KEY in $ROOT_ENV"
fi
