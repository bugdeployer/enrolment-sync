# Enrolment Sync

## Overview

Enrolment Sync synchronizes student enrolment records exported from a Student Information System (SIS) as CSV into a PostgreSQL database.

It provides a web interface, a command-line interface and an HTTP API, all intended to share one import core so behaviour is the same across entry points.

The import process follows five stages:

**Upload → Parse → Validate → Diff Preview → Apply**

## Technology Stack

| Component | Technology |
|---|---|
| Backend | PHP 8.4 |
| Database | PostgreSQL 16 |
| Frontend | React, TypeScript, Vite (Node.js 22) |
| Runtime environment | Docker Compose |
| Tests | PHPUnit 13 |

## Project Status

Development is incremental, one reviewed task at a time (see `docs/IMPLEMENTATION_PLAN.md`). The foundation is in place; **the import itself is not implemented yet**.

| Area | State |
|---|---|
| Runtime (PHP 8.4, PostgreSQL 16, Node 22, Compose) | Done (Task 01) |
| HTTP API: front controller, router, error envelope, `GET /api/health` | Done (Task 02) |
| CLI: `bin/sync`, argument validation, exit codes, error boundary | Done (Task 03). `create-schema` and `import` validate their arguments and then fail with `not_implemented`. |
| Test infrastructure: PHPUnit, disposable test database, connection factory, central composition | In review (Task 04) |
| Schema, CSV parsing, validation, classification, persistence, preview/apply, web UI | Not started |

Design and decisions: `docs/REQUIREMENTS.md`, `docs/DECISIONS.md`, `docs/ARCHITECTURE.md`, `docs/IMPLEMENTATION_PLAN.md`. A record of AI-assisted development is in `docs/AI_USAGE.md`.

## Running the application

```powershell
docker compose up
```

- API (loopback only): `http://127.0.0.1:8080/api/health`
- PostgreSQL is internal to the Compose network and is not published to the host.
- The web service is a placeholder until Task 29.

CLI (inside the API container):

```powershell
docker compose exec api php bin/sync --help
```

Configuration comes from environment variables; see `.env.example` for the local-only defaults.

## Running the tests

Dependencies are installed once through the `api` service (the test runner has no internet access and reads the same `vendor` volume):

```powershell
docker compose run --rm --no-deps api composer install
```

| Purpose | Command |
|---|---|
| Everything (starts the disposable test database) | `docker compose --profile test run --rm test` |
| Unit tests only (no PostgreSQL is started) | `docker compose --profile test run --rm --no-deps test vendor/bin/phpunit --testsuite unit` |
| One suite | `docker compose --profile test run --rm test vendor/bin/phpunit --testsuite integration` (or `contract`) |
| Stop and remove the test database | `docker compose --profile test rm -sf db-test` |

Do not use `docker compose down` to clean up test containers: it also removes the application services.

Suites: **unit** (no database), **integration** (real PostgreSQL 16 on `db-test`), **contract** (subprocesses: `php bin/sync` and a temporary `php -S` HTTP server).

### Test isolation

- Tests run against `db-test`, a separate disposable PostgreSQL 16 service with its own credentials (`TEST_DB_*`), `tmpfs` storage and no published port. It exists only under the `test` Compose profile, so `docker compose up` does not start it.
- The `test` runner and `db-test` sit on an `internal` network with no external connectivity and no route to the application's network. The runner holds only test credentials and mounts the sources read-only.
- The test database carries a persisted, database-level marker. Before any destructive statement, `tests/Support/TestDatabaseGuard` verifies on the same connection the database name, the connected user, and the marker through the `pg_db_role_setting` catalog (a session-level `SET` cannot satisfy it). Every `TEST_DB_*` value is required; there is no fallback to the application's `DB_*` settings, and any verification error means refusal.
- `db-test` keeps running between runs. Each integration test resets the `public` schema first, so runs are independent without manual cleanup.
- Limitation: inside the disposable server, tests connect as PostgreSQL's bootstrap superuser, like the application database in this development setup. A non-superuser test role is deferred.
