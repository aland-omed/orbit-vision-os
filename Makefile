# Orbit Vision OS local commands. See docs/GETTING-STARTED.md.
# PHP 8.5 and Node 24 must be on PATH. On macOS with Homebrew kegs, the keg directories below are
# put first when they exist; elsewhere set PHP_BIN / NODE_BIN or rely on PATH.
PHP_BIN  ?= /opt/homebrew/opt/php/bin
NODE_BIN ?= /opt/homebrew/opt/node@24/bin
export PATH := $(if $(wildcard $(PHP_BIN)),$(PHP_BIN):)$(if $(wildcard $(NODE_BIN)),$(NODE_BIN):)$(PATH)

SHELL := /bin/bash
COMPOSE := $(shell docker compose version >/dev/null 2>&1 && echo "docker compose" || echo "docker-compose")
DC := $(COMPOSE) -f docker/compose.yml --env-file .env
PROCFILE ?= Procfile.subscription

.PHONY: help setup env fonts templates-repo render-proof up down dev dev-subscription stop restart logs logs-data doctor backup restore-drill test seed migrate recover

help:
	@grep -E '^[a-z-]+:.*## ' $(MAKEFILE_LIST) | awk -F':.*## ' '{printf "  %-10s %s\n", $$1, $$2}'

setup: env ## Install dependencies, start data services, migrate, install Chromium and fonts
	composer install --no-interaction
	npm --prefix frontend install
	npm --prefix services/agent install
	npm --prefix services/render install
	cd services/render && npx playwright install chromium
	$(MAKE) fonts
	$(MAKE) templates-repo
	$(MAKE) up
	$(MAKE) migrate
	python3 scripts/with-workspace.py php artisan db:seed --force

env: ## Create .env files from examples and generate local secrets (vendor keys stay empty)
	@bash scripts/init-env.sh

fonts: ## Download OFL fonts for the render service
	@bash scripts/fonts.sh

templates-repo: ## Create services/templates-repo (its own git repo) from services/templates-seed, once; SYNC=1 adds seed changes as a new commit
	@SYNC=$(SYNC) bash scripts/init-templates-repo.sh

render-proof: ## Render feed_post_v1 fixtures (ckb, ar, en, mixed) and check text, fonts and glyphs; OUT=dir
	cd services/render && npx tsx scripts/render-proof.ts $(or $(OUT),../../storage/app/orbit/_proof/render)

up: ## Start Postgres and Redis and wait for healthchecks
	$(DC) up -d --wait

down: ## Stop Postgres and Redis containers (volumes are kept)
	$(DC) stop

dev: up ## Start everything with overmind (subscription sign-in by default; PROCFILE=Procfile.dev uses the mode in .env)
	overmind start -f $(PROCFILE)

dev-subscription: up ## Run with your local Claude/Codex sign-ins; never falls back to paid API billing
	overmind start -f Procfile.subscription

stop: ## Stop overmind processes and data services
	-overmind quit
	$(DC) stop

restart: stop dev ## Stop then start everything

logs: ## Connect to overmind processes; data service logs with `make logs-data`
	overmind connect

logs-data:
	$(DC) logs -f

doctor: ## Verify toolchain, services, fonts, env files and key presence (never prints values)
	@bash scripts/doctor.sh

backup: ## Dump Postgres and tar storage/app/orbit + private to storage/app/private/backups/<ts>/ (BACKUP_KEEP=7)
	@python3 scripts/with-workspace.py bash scripts/backup.sh

restore-drill: ## Restore the latest backup into a new throwaway database and temp dir; verify counts, fingerprints, hashes
	@bash scripts/restore-drill.sh

migrate: ## Run migrations as the schema owner orbit_migrator (runtime role orbit_app has no DDL)
	python3 scripts/with-workspace.py php artisan migrate --database=pgsql_migrator --force

recover: ## Re-queue steps whose agent stopped beating and run missed schedules once
	python3 scripts/with-workspace.py php artisan orbit:recover

seed: ## Seed the development database (owner@orbit.test; password file in storage/app/private)
	python3 scripts/with-workspace.py php artisan db:seed --force

test: ## Pest, PHPStan, Pint check, and Vitest in both services. No external calls.
	vendor/bin/pest
	vendor/bin/phpstan analyse --memory-limit=1G --no-progress
	vendor/bin/pint --test
	npm --prefix services/agent test
	npm --prefix services/render test
