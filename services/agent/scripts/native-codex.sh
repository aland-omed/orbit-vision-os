#!/bin/sh
# Preserve the official client's native credential storage, without loading user hooks/config.
set -eu
if [ "$1" = exec ]; then
  shift
  exec "$ORBIT_NATIVE_CODEX_BIN" exec --ignore-user-config --ignore-rules "$@"
fi
exec "$ORBIT_NATIVE_CODEX_BIN" "$@"
