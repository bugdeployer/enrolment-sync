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

## First run

On a fresh checkout, install the PHP dependencies **before** starting the stack. The first command builds the PHP image if needed; the `vendor` volume it fills is shared by the API and the test runner:

```powershell
docker compose run --rm --no-deps api composer install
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

The test runner has no internet access and reads the `vendor` volume filled by the `composer install` step of [First run](#first-run); do that first on a fresh checkout.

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
- The `test` runner and `db-test` sit on an `internal` network with no external connectivity and no route to the application's network. The runner's environment holds only test credentials. Its source mounts are read-only and limited to `bin`, `public`, `src`, `tests`, `sample` and `phpunit.xml.dist`; the project root is not mounted, so a local `.env` or `.git` is not visible inside it.
- The test database carries a persisted, database-level marker. Before any destructive statement, `tests/Support/TestDatabaseGuard` verifies on the same connection the database name, the connected and session users, and the marker through the `pg_db_role_setting` catalog. It refuses a missing, wrong or ambiguous persisted marker and a session value that conflicts with the persisted one; because the persisted marker is required, a session-level `SET` can never make an unmarked database acceptable. (A session value identical to a valid persisted marker is not detected and does not need to be.) Every `TEST_DB_*` value is required; there is no fallback to the application's `DB_*` settings, and any verification error means refusal.
- Administrative statements on throwaway scratch databases (used to test those refusals) run through one verified connection to the marked test database, which is re-verified immediately before each statement; cleanup only drops databases the helper created. `CREATE`/`DROP DATABASE` cannot run in a transaction, so verification and statement are not atomic.
- The runner identifies itself with an explicit marker (`TEST_RUNNER=compose-test-runner`), and `TestRunnerIsolationTest` checks the runner's configuration and mounts. Inside the runner those checks cannot skip: missing, empty or inconsistent `DB_*`/`TEST_DB_*` settings, a host other than `db-test`, extra entries in the project root or a visible `.env` all fail, with messages that name variables only and never print credential values. `phpunit.xml.dist` sets `failOnSkipped`, so any unexpected skip fails the run (running the contract suite outside the runner therefore fails, deliberately; the unit suite has no such dependency).
- `db-test` keeps running between runs. Each integration test resets the `public` schema first, so runs are independent without manual cleanup.
- Limitation: inside the disposable server, tests connect as PostgreSQL's bootstrap superuser, like the application database in this development setup. A non-superuser test role is deferred.
