#!/usr/bin/env bash
# Runs once, on first start of an empty data volume.
#   orbit_migrator  owns the schema; used only by `php artisan migrate --database=pgsql_migrator`
#   orbit_app       runtime role for Laravel; DML grants only (no DDL, no TRUNCATE, no RLS bypass)
#   orbit_sessions  the agent service's session store; session_transcripts only
# pgvector is created here because CREATE EXTENSION vector needs superuser.
set -euo pipefail

psql -v ON_ERROR_STOP=1 --username postgres --dbname postgres \
  -v migrator_pw="$ORBIT_MIGRATOR_DB_PASSWORD" -v app_pw="$ORBIT_APP_DB_PASSWORD" -v sessions_pw="$ORBIT_SESSIONS_DB_PASSWORD" <<'SQL'
CREATE ROLE orbit_migrator LOGIN PASSWORD :'migrator_pw' NOSUPERUSER NOCREATEROLE NOCREATEDB NOBYPASSRLS;
CREATE ROLE orbit_app LOGIN PASSWORD :'app_pw' NOSUPERUSER NOCREATEROLE NOCREATEDB NOBYPASSRLS;
CREATE ROLE orbit_sessions LOGIN PASSWORD :'sessions_pw' NOSUPERUSER NOCREATEROLE NOCREATEDB NOBYPASSRLS;
CREATE DATABASE orbit OWNER orbit_migrator;
CREATE DATABASE orbit_testing OWNER orbit_migrator;
SQL

for db in orbit orbit_testing; do
  psql -v ON_ERROR_STOP=1 --username postgres --dbname "$db" -v db="$db" <<'SQL'
CREATE EXTENSION IF NOT EXISTS vector;
REVOKE ALL ON SCHEMA public FROM PUBLIC;
ALTER SCHEMA public OWNER TO orbit_migrator;
GRANT USAGE ON SCHEMA public TO orbit_app, orbit_sessions;
GRANT CONNECT ON DATABASE :"db" TO orbit_app, orbit_sessions;
REVOKE TEMPORARY ON DATABASE :"db" FROM PUBLIC;
-- Tables and sequences created later by orbit_migrator get DML grants for orbit_app.
-- Exceptions (events append-only, session_transcripts) are revoked in their migrations.
ALTER DEFAULT PRIVILEGES FOR ROLE orbit_migrator IN SCHEMA public
  GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO orbit_app;
ALTER DEFAULT PRIVILEGES FOR ROLE orbit_migrator IN SCHEMA public
  GRANT USAGE, SELECT ON SEQUENCES TO orbit_app;
SQL
done
