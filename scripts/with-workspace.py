#!/usr/bin/env python3
"""Run a command in the selected workspace; never opens dotenv or provider credential files.

Without storage/app/private/workspace.json the command runs unchanged against the database and
Redis named in .env. With it, the command is routed to an isolated `orbit_clean_*` database and
Redis DB (docs/OPERATIONS.md, "Workspaces"). An invalid selection refuses to start.
"""
import json
import os
from pathlib import Path
import re
import sys
from urllib.parse import urlsplit, urlunsplit, parse_qsl, urlencode


def workspace_environment(root, manifest, environment):
    env = dict(environment)
    if not manifest.exists():
        return env
    data = json.loads(manifest.read_text())
    if not isinstance(data, dict):
        raise ValueError("Invalid workspace selection")
    identity = data.get("id")
    database = data.get("database")
    redis_db = data.get("redis_db")
    if (data.get("version") != 1 or not isinstance(identity, str)
            or not re.fullmatch(r"clean_[a-z0-9_]+", identity)
            or database != "orbit_" + identity
            or type(redis_db) is not int or not 2 <= redis_db <= 14):
        raise ValueError("Invalid workspace selection; startup refused")
    state = root / "services/agent/var/workspaces" / identity
    files = root / "storage/app/private/workspaces" / identity / "files"
    env.update({
        "ORBIT_WORKSPACE_DATABASE": database,
        "ORBIT_WORKSPACE_REDIS_DB": str(redis_db),
        "DB_DATABASE": database,
        "DB_URL": "",
        "REDIS_DB": str(redis_db),
        "REDIS_STREAMS_DB": str(redis_db),
        "REDIS_CACHE_DB": str(redis_db),
        "ORBIT_AGENT_STATE_DIR": str(state),
        "ORBIT_NATIVE_CLAUDE_CONFIG_DIR": str(root / "services/agent/var/subscription/claude"),
        "ORBIT_SCRATCH_ROOT": str(root / "storage/app/orbit/workspaces" / identity / "scratch"),
        "ORBIT_PRIVATE_STORAGE_ROOT": str(files),
        "ORBIT_TASK_INPUT_ROOT": str(files / "orbit/template-tasks"),
        "BACKUP_DB": database,
        "HORIZON_PREFIX": "orbit_" + identity + "_horizon:",
        "ORBIT_TESTING_ENDPOINTS": "false",
        "ORBIT_PROOF_SCHEDULE": "false",
    })
    if env.get("REDIS_URL"):
        parts = urlsplit(env["REDIS_URL"])
        query = urlencode([(key, value) for key, value in parse_qsl(parts.query) if key not in ("db", "database")])
        env["REDIS_URL"] = urlunsplit(parts._replace(path="/" + str(redis_db), query=query))
    return env


if __name__ == "__main__":
    root = Path(__file__).resolve().parent.parent
    try:
        env = workspace_environment(root, root / "storage/app/private/workspace.json", os.environ)
        if len(sys.argv) < 2:
            raise ValueError("A process command is required")
        os.execvpe(sys.argv[1], sys.argv[1:], env)
    except (ValueError, OSError, KeyError):
        print("Orbit workspace selection is invalid or unavailable; nothing started.", file=sys.stderr)
        raise SystemExit(1)
