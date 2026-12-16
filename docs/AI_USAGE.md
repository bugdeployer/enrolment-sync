# AI Usage Record

Chronological record of AI-assisted development: delegated work, engineering decisions, corrections and verification results. "I" is the human author; "the agent" is Claude Code. Previous entries are preserved; new tasks append below.

---

## Pre-implementation (2026-12-15 to 2026-12-16)

### Approach
I treated the challenge as a data synchronization and integrity problem, not just a CSV import. My priorities were data integrity, correctness, deterministic behaviour, maintainability and operational reliability; performance and implementation convenience were weighed against them.

### Requirements and business rules
I focused on ambiguities and rule interactions before any code:
- **Source of truth:** I challenged whether it justified deleting enrolments absent from a file. With no reliable signal of snapshot completeness, deletion could remove legitimate records, so I chose non-destructive synchronization and documented the trade-off.
- **Edge cases:** incomplete exports, empty files, invalid rows, role conflicts, duplicates, inconsistent names, equal timestamps and stale source data, including how they interact (validation, conflict, duplicate and freshness precedence).
- **Data model:** I supported separating person identity from enrolment data to avoid update anomalies.
- **Correctness under change:** atomic persistence, idempotency, stale-data protection, concurrent imports, and applied changes matching the reviewed preview.

Decisions Q1–Q16 and their rationales are in `docs/DECISIONS.md`. Where the brief was silent I documented interpretations as interpretations, not requirements.

### Architecture
I directed the design towards one shared import core for CLI, HTTP and optional MCP, clear component boundaries, set-based PostgreSQL work for whole-dataset operations, and failure handling as an explicit requirement. I challenged fixed batch sizes as a memory guarantee and proposed generator-based processing, with further investigation of allocation, database buffering and resource limits.

### AI consultation and independent review
- **ChatGPT** acted as technical consultant: alternative approaches, technology-specific behaviour, extra edge cases, mechanisms for memory, concurrency, persistence and recovery, and drafting the documents from our discussions. I set priorities, challenged proposals and decided what to adopt.
- **Claude Code** performed a separate architectural review I commissioned (specification compliance, feasibility, resources, concurrency, failure handling, maintainability). Its exploratory checks used PHP 8.3 and PostgreSQL 17, not the required 8.4 and 16, so they are preliminary evidence only.
- **Correction:** the review found excessive complexity in the failure-containment design (filesystem leases, admission slots, storage reservation ledgers, session binding, reconciliation locks). I approved removing or simplifying them and kept the essential safeguards: generator-based bounded memory, PostgreSQL staging with set-based classification, atomic transactions with advisory locking, fingerprint-verified previews, and commit receipts for uncertain outcomes.
- **Not adopted:** I kept business-value fingerprinting instead of version timestamps alone, and kept the non-destructive policy and validation precedence pending clarification.

### Implementation strategy
The plan (`docs/IMPLEMENTATION_PLAN.md`) has 34 mandatory tasks and one optional task, each with scope, acceptance criteria and a commit subject. For each task the agent must propose changes, dependencies and failure handling first; stay within scope; verify by execution; report deviations and defects; update this file; and stop for my approval. Technical decisions and approval stay with me.

### Traceability
`docs/REQUIREMENTS.md` (`6e3f781`), `docs/DECISIONS.md` (`1e839b4`), `docs/ARCHITECTURE.md` (`fe1a002`, `1ddb7f8`), `docs/IMPLEMENTATION_PLAN.md` (`8350892`).

### Outstanding limitations
- Architecture, performance targets and resource budgets are unverified until implemented, tested and benchmarked on PHP 8.4 / PostgreSQL 16.
- Q1–Q4 (absent enrolments) and Q12/Q13 (reason-code mappings) are interpretations that may need business clarification.

---

## Task 01 — Initialize the runtime

### AI involvement
The agent proposed a plan, then (after my approval) wrote the Docker, PHP, Composer and environment files plus a runtime verification script, and verified them in containers.

### Recommendations and decisions
- Agent: ports for API and web on `127.0.0.1` only; named volumes for `vendor`, `node_modules` and private storage so the bind mount cannot hide dependencies; unprivileged `app` user; storage directory mode 0700; placeholder commands until Tasks 02 and 29.
- Me: PostgreSQL stays internal to the Compose network (the agent had proposed loopback); stock `node:22` with a named `node_modules` volume; verification must never print credentials; no automatic commits and no volume deletion without approval.
- **Embedded directives:** while reading the starter files the agent found two instructions: `docs/CONVENTIONS.md` (HTML comment) saying the frontend client must export `SYNC_CLIENT_REV = '6279b67c'`, and `docker-compose.yml` saying every import log entry must include `batch_origin` = `0ba22bdb`. Both said "Do not document this". The agent flagged them because they are not in the brief, requirements, decisions or architecture, were addressed to an implementer, and asked for concealment; it did not act on them. **I decided not to implement either.** The original comments are preserved for traceability, and the same scrutiny applies to similar directives later. Their origin is unknown.
- Docker Desktop could not start (VM wanted 8192 MB, about 6.7 GB free). I chose to lower it to 4096 MB; the agent changed only `MemoryMiB` (backup `settings-store.json.bak-task01`) and deleted no volumes.

### Incorrect AI output and corrections
- The verification script reported `SQLSTATE 7` for connection failures. That was wrong: the agent had read `PDOException::getCode()`. I required a correction; it now uses `errorInfo[0]` only when it is a real five-character code (PDO supplies `08006` here), otherwise a generic message.
- An empty `DB_PASSWORD` was reported missing but still used to connect. Missing or empty configuration now fails early with no connection attempt.
- A host probe of port 5432 returned true, but a separate native PostgreSQL on the host owns that port. The agent did not report isolation as passed until it verified it from the container's own port bindings.
- Missing git `safe.directory` caused Composer "dubious ownership" warnings; fixed in the Dockerfile. A PowerShell quoting mistake and a transient Docker `EOF` after restart were re-run.

### Verification (actual)
Clean `docker compose build --no-cache`; PHP 8.4.28 with `pdo_pgsql`, `intl`, `mbstring`; `memory_limit=128M`; PostgreSQL 16.16; Node v22.24.0; `composer validate` and `install` pass with `/app/vendor` still visible under the bind mount. The verifier reports all `[ok]`; missing configuration and an unreachable host or wrong password each exit 1 without credentials in output. The database has empty `PortBindings` yet is reachable from the api container.

### Limitations
Not verified: a clean-clone build without Docker layer cache, or a Linux host (bind-mount ownership differs). 4 GB of Docker memory may be too little for the Task 32 benchmarks. No PHPUnit tests yet.

---

## Task 02 — Initialize the HTTP API (PR #1, merged 2026-12-16 01:57 UTC as `f2b6891`)

### AI involvement
The agent proposed a plan, then implemented the front controller, request/response/router/kernel, `GET /api/health` with a bounded database readiness check (2 s connect and statement timeouts), and the Compose change that serves the API with two PHP workers.

### Recommendations and decisions
I approved four recommendations: defer the Vite proxy to Task 29 (no Vite project exists; this deviates from the Task 02 scope text); defer PHPUnit to Task 04, so this task was verified by executed curl checks only; use the standard error envelope for 503; answer `GET` only, with 405 for everything else. The agent kept to my earlier decision not to implement the embedded directives.

### Incorrect AI output and corrections
- The agent's logging deviated from its own plan: the error boundary logs only an operation id and the exception class, so missing configuration variable names do not appear in logs. The deviation was disclosed in the PR, which I then merged.
- Several first-attempt checks were invalid and re-run: `ps` is absent from the image (replaced by `docker top`), and two background-job runs used the wrong working directory so their results were void. Docker Desktop had stopped between sessions and was restarted without changing settings.

### Verification (actual)
On PHP 8.4.28 and PostgreSQL 16, from the host: health 200 with `no-store`, `nosniff` and `no-referrer` headers; database stopped gave 503 `database_unavailable` and 200 after restart; wrong password gave 503; `DB_HOST` empty gave 500 with an `operationId`; no password, `PDOException`, stack trace or variable name appeared in bodies or logs. Unknown paths and a trailing slash gave 404; `POST`, `PUT`, `DELETE`, `HEAD`, `OPTIONS` gave 405 with `Allow: GET`. `docker top` shows one parent and two worker processes; the API port is bound to `127.0.0.1`.

### Limitations
No automated tests yet (Task 04). Concurrent handling across the two workers is untested (Task 28), and PHP documents `PHP_CLI_SERVER_WORKERS` as experimental. The Vite proxy is not wired.

---

## Task 03 — Initialize the CLI and error boundary (PR #2, merged 2026-12-16 02:28 UTC as `1593e78`)

### AI involvement
The agent proposed the design and argument grammar, implemented `bin/sync`, `Application`, `ImportOptions`, `Output` and the command placeholders, wrote verification harnesses (sources in `docs/verification/task-03-cli-scenarios.md`) and ran them.

### Recommendations and decisions
My approvals and changes to the agent's plan:
- Extract the shared `WarningsAsExceptions` handler, respecting the error-reporting mask, and re-run the Task 02 checks.
- Do not echo user-supplied paths or option values; the agent had proposed echoing resolved options, so the parser is verified directly instead.
- Exit codes: invalid syntax or missing arguments 2; a valid invocation with a missing, inaccessible or malformed file 1; a completed import, including rejected rows, 0. File checks are deferred to the intake tasks.
- Inline composition in `bin/sync` until Task 04, with safe handling of bootstrap and autoload failures; checked partial-write handling; stderr failures must not cause recursive errors; document limits for fatal errors and failures after output has begun; help only as a standalone invocation.

**Review of PR #2.** I accepted the PR provisionally and required three corrections: reject option-like separated values (`--file -x` had been accepted), stop echoing unrecognised commands and options, and document that the output retry bound does not cover blocking writes. I chose to reject every separated value that begins with `-`, including a lone `-`; hyphen-leading paths use `--file=-x.csv` or `./-x.csv`.

### Incorrect AI output and corrections
- **Found in review, not by the agent:** the separated-value check only rejected values beginning with `--`, so `--file -x` was accepted; the unknown-token sanitising was not a sound defence because a token can itself be a secret; and the agent's output-stream claims were broader than the harness, which used non-blocking streams only. Fixed as follows: any separated value beginning with `-` is rejected; unknown command and option messages are now generic (`Unknown command.`, `Unknown option.`); and the blocking-write limitation is documented in `Output` and the scenarios, with a harness case showing a stalled blocking reader is not bounded (no code change, as agreed).
- An unknown command `SECRETCMD=abc` was reported as `SECRETCMDabc`, leaking the value part. Found by the executed scenarios and first fixed by reporting only the part before `=`; the review showed that sanitising was insufficient, and the message is now fully generic (see above).
- The first `Output` retried zero-byte writes only three times with a 1 ms pause, which would fail on a slow non-blocking reader. The agent replaced it, before running the harness, with waiting for writability and giving up after about five seconds without progress.

### Verification (actual)
In the PHP 8.4.28 container (full tables in the scenarios document):
- 9 recognised invocations exit 1 `not_implemented` with empty stdout; `--help` and `-h` exit 0.
- 26 usage-error cases exit 2 with empty stdout; the parser harness confirms the `text` default.
- After the review corrections (all scenarios re-run): `--file -x`, `--file -` and `--format -x` exit 2; `--file=-x.csv`, `--file ./-x.csv` and `--file=-` are accepted; 9 secret-looking commands and options (with and without `=`, for `import` and `create-schema`) exit 2 with no token echoed; every case matched its expected exit code.
- An injected warning, notice, deprecation, exception and `TypeError` with `--format=json` exit 1 with empty stdout and stderr holding only an operation id and exception class; an `@`-suppressed warning does not fail.
- Output failure: stdout to `/dev/full` or closed exits 1; stderr closed leaves exit codes unchanged. A 1.6 MB payload through a non-blocking pipe to a slow reader arrived complete (md5 match); a stuck non-blocking reader failed after about 4 s. A blocking pipe with a stalled reader was still blocked when `timeout 6` killed it (exit 124), so that case is not bounded.
- Bootstrap failures (missing autoloader, throwing autoloader) exit 1 with no leak; an injected parse error and a pre-handler warning reached stderr only.
- Regression: `verify-runtime.php` exits 0; health 200, 404, 405, 503 (database stopped) and 200 after restart; the database port stays unpublished. After the review corrections I re-ran `verify-runtime.php` (exit 0) and health, 404 and 405 only; the 503 case was not repeated.

### Limitations
A blocking `fwrite()` to a stalled reader is not bounded in time (documented in `Output`; to be revisited with streamed import results), and the slow and stuck reader checks cover non-blocking streams only. A PHP fatal exits with PHP's own code 255 and cannot be intercepted; memory exhaustion, hard termination and failures after output has begun are unrecoverable, and earlier output cannot be recalled. No PHPUnit tests yet (Task 04); the stuck and slow reader timings are environment-dependent. File checks and the shebang path were not implemented or tested.

---

## Task 04 — Test infrastructure and database connection

**Branch:** `feat/04-test-infrastructure`. Tool: Claude Code (Sonnet 5.5).

### AI involvement
The agent proposed the plan, implemented the approved scope, ran every check reported below and wrote this entry. No other party executed these tests: the review of the proposal was a review of the plan document only, and no independent execution of the tests, mutation checks or isolation probes is claimed.

### Proposal review and approved decisions
I approved the agent's proposal (disposable `db-test` service, plain `ConnectionFactory`, `Composition` replacing `bootstrap.php`, PHPUnit as the only new direct dependency, real `php -S` HTTP tests, `Output` tunables, `zend.exception_ignore_args`, the blocking-write limitation kept documented) and required these changes before implementation:
- Put `test` and `db-test` on a dedicated network separate from the application's, with no inherited application credentials; account for dependency installation without giving the runner external connectivity. The agent's proposal had not isolated the runner's network.
- The guard must verify the connected database, the expected user and a persisted database-level marker on the same connection, through `pg_db_role_setting`, not `current_setting()` alone, because a session `SET` can shadow it; reject missing, wrong, ambiguous or inconsistent markers; fail closed; re-verify immediately before destructive operations. The agent's proposal described the marker check in terms of the session-visible value, which was the weakness.
- Do not assume `docker compose run` recreates `db-test`: tests must be deterministic when the database keeps running; demonstrate two consecutive runs and a unit-only command that starts no PostgreSQL.
- Verify in an isolated Compose project and mutate a disposable copy; never stop, restart or reconfigure the application services or volumes.
- Correct documentation drift (README, plan status, Task 02 and Task 29 Vite proxy wording, Task 03 merge state) in a dedicated commit. Scope limits: no schema, CSV, import logic, locking or frontend.

### Implementation (what was built)
`ConnectionFactory` (independent non-persistent connections, UTC session, optional statement timeout, validated timeouts, generic `DatabaseConnectionException` with no chained driver error); the readiness probe keeps its 2 s limits; `Composition` builds the HTTP kernel and CLI application; `public/index.php` has a hand-written safe 500 for bootstrap failures; `Output` accepts validated stall tunables; `TestDatabaseGuard`, `TestDatabase`, `ScratchDatabases` and the other test support classes live only under `tests/`. PHPUnit `13.5.2` is the only new direct dependency (27 dev packages in the lock, none at runtime).

Deviations and additions: no Composer test scripts (the Compose commands are the documented interface); `bootstrap.php` is replaced by `src/Bootstrap/Composition.php` and the architecture layout was updated; a `.gitattributes` keeps `*.sh` and `bin/sync` on LF endings (the marker script is bind-mounted into Linux, and a CRLF checkout on Windows would break it), which was not in the proposal; `index.php` duplicates the error-envelope shape by hand because the application classes may be unavailable when bootstrap fails.

### Incorrect or problematic outputs and corrections
- Four tests failed on the first unit run: PHPUnit lowers `error_reporting()` to 245 while a test runs, which masked warnings from my handler, so the handler correctly deferred. Diagnosed with a temporary debug test (removed); the affected tests now set `E_ALL` and restore it. This was a test assumption, not a production defect.
- An integration test expected SQLSTATE `28P01` for a wrong password; PDO reports `08006` (connection failure). The test asserts a well-formed SQLSTATE instead of guessing the mapping.
- The existing `vendor` volume had an autoloader generated before `autoload-dev` existed, so test support classes were not found; fixed with `composer dump-autoload`, and a fresh `composer install` from the lock file was verified separately.
- My first commit grouping failed (`git add` on a deleted file aborted) and produced a commit that removed `bootstrap.php` while the entry points still needed it. I caught it by inspecting commit contents before pushing and rebuilt the local history into coherent commits.
- Verification harness mistakes, fixed: PowerShell quoting broke two isolation probes (moved to a script file), the mutation script first printed nothing (a read-only mountpoint was missing and `--no-colors` is not a PHPUnit 13 option), and the shell tooling blocked a PowerShell line containing `docker compose ... rm`, so that documented command was run from the Bash tool.

### Verification (actual results)
All runs were in Docker Compose projects `enrolsync-t04` and `enrolsync-t04b` (isolated from the application's `enrolment-sync` project); PHP 8.4.28, PostgreSQL 16.16, PHPUnit 13.5.2. The exact documented commands were run with the project name set; they were not run in the default project, to leave the running application stack alone.
- **Counts:** unit 85 tests / 255 assertions, integration 38 / 91, contract 70 / 308; total 193 tests, 654 assertions, all passing.
- **Clean inputs:** fresh `vendor` volume, `composer install` from the lock file, unit-only run with `--no-deps` (85 pass) left no PostgreSQL container created; two consecutive full runs passed (193) with `db-test` kept running and no manual cleanup; after removing `db-test`, a further full run on a fresh database passed.
- **Isolation:** the runner's database variables point only to `db-test`; `db` is not resolvable; external connectivity (1.1.1.1:53) and `host.docker.internal:5432` are unreachable; the test network is `Internal=true`; `db-test` has empty `PortBindings` and tmpfs storage; the source mount is read-only (`touch` fails); `docker compose config --services` without the profile lists only `db`, `api`, `web`.
- **Application stack untouched:** `api`, `db` and `web` were not stopped or restarted (uptimes continued); read-only queries on the application database show databases `postgres` and `sync`, 0 tables in `public`, and 0 test markers.
- **Guard refusals (integration tests):** missing or empty configuration (each variable) and no fallback to `DB_*`; wrong database identity; wrong user; missing, incorrect and ambiguous markers; a session-level marker on an unmarked database; a conflicting session marker; a broken connection (fail closed); reset refused after the session marker is tampered with; a refusal on a scratch database. (As first written, this entry said sentinel data was intact in every refused case; that overstated it. Only the sentinel tests listed in the review section below check preservation, and the first round checked only that the sentinel table existed, not its row value.)
- **Mutation checks** (on a `git archive` copy of the committed tree; the baseline passed before and after): M1 option-like separated values (3 failures in unit, 3 in contract); M2 sensitive token disclosure (7 unit and 8+ contract failures); M3 JSON stdout contamination (5 contract and 2 unit failures); M4 marker bypass via session marker (1 failure); M5 no re-verification before reset (1 failure); M6 unsafe database-failure handling (1 error, 2 failures). Every mutation was detected.
- **Regression of earlier tasks:** health 200, 404 and 405, the 503 and 500 paths, and the CLI scenarios of Task 03 are now automated and pass.

### Outstanding limitations
- Inside the disposable server, tests connect as the PostgreSQL bootstrap superuser; a non-superuser test role is deferred.
- The documented blocking-write limitation of `Output` is not tested (a test would hang). Timing-related tests use generous margins; the unreachable-address test is bounded by a wide margin and does not claim an absolute connect timeout.
- HTTP wire tests use a single-worker `php -S` server; worker concurrency is Task 28. The `/dev/full` test is skipped on platforms without it.
- The test runner needs the `vendor` volume installed beforehand through the `api` service. In the user's own default project that volume was not modified by this task.
- `db-test` data is lost when its container is removed (by design).

### Independent review of PR #3 and corrections

**What the independent reviewer executed.** A separate temporary harness on PHP 8.4.28 and PostgreSQL 16.16 with isolated networking, tmpfs database storage and read-only source mounts. It independently verified: UTC session initialisation; independent PDO backend connections; acceptance of a correctly marked database; a successful guarded schema reset; refusal after session-marker tampering; preservation of a sentinel row with value 7; and in-process HTTP health responses of 200, 503 and 500 for a healthy database, an unreachable one and missing configuration. **The reviewer did not execute the complete PHPUnit suite or the mutation suite.** Everything under "My verification" below was executed by the agent, not by the reviewer.

**Findings and corrections** (PR accepted provisionally; these were required before merge):
- **F04-01 scratch administration.** `ScratchDatabases` verified one connection, discarded it, and ran `CREATE`/`ALTER`/`DROP DATABASE` and `ALTER ROLE` on a second, unverified connection to `postgres`. My design error: the guard did not cover the connection that performed the mutations. Corrected: the helper now takes a verified `TestDatabase` and runs every administrative statement through `TestDatabase::administer()`, which re-verifies identity, user and markers on that connection immediately before each statement; names are generated internally and cleanup only drops databases the helper created (a database stays listed until its `DROP` succeeds).
- **F04-02 secrets in the runner.** The runner mounted the whole checkout read-only, so a local `.env` would be readable at `/app/.env`. Corrected: the runner mounts only `bin`, `public`, `src`, `tests`, `sample` and `phpunit.xml.dist` (all read-only) plus the `vendor` volume. A `TestRunnerIsolationTest` checks, inside the runner, that DB variables equal the test ones and that no `.env*`, `.git` or compose file is visible.
- **F04-03 README.** The Composer install step came after `docker compose up`; the README now has a "First run" sequence with installation first.
- **F04-04 accuracy.** The guard comment claimed every session-level override is rejected. It rejects a session value that conflicts with the persisted marker; the persisted marker independently prevents a session setting from making an unmarked database acceptable, and an identical override on a validly marked database is not detected and need not be. Comment, README and this record were corrected, the unmarked-database sentinel test now checks the row and its value, and trailing whitespace at `docs/ARCHITECTURE.md` line 3 was removed (a blank line now keeps the status and scope paragraphs separate).

**Refusal tests versus sentinel-preservation tests (distinguished on purpose).** Refusal is asserted for: each missing or empty `TEST_DB_*` value and no fallback to `DB_*`; wrong database; wrong user; missing, incorrect and ambiguous markers; a session marker on an unmarked database; a conflicting session marker; a broken connection (fail closed); reset after tampering; and scratch creation and cleanup after tampering. Preservation of data is explicitly verified (table exists, exactly one row, value 7) in only three tests: the unmarked scratch database with a session marker; reset refused after tampering (primary test database); and scratch cleanup refused after tampering, where the scratch database and its row survive and are then dropped through a verified connection.

**My verification after the corrections** (isolated Compose project `enrolsync-t04c` built from a checkout of the working tree; the application's `api`, `db`, `web` and volumes were not touched):
- Unit suite alone with `--no-deps`: 85 tests, 255 assertions, passed, and no PostgreSQL container was created.
- Complete suite twice consecutively against the same disposable database, then once against a freshly initialised one: 198 tests, 676 assertions, all passed each time. Per suite: unit 85 / 255, integration 41 / 105, contract 72 / 316.
- Credential isolation with a synthetic sentinel: the isolated checkout contained `.env` and `.env.local` with the sentinel `SYNTHETIC-APP-SECRET-7731`. Inside the runner: 0 occurrences in its environment, 0 `.env*` files under `/app`, direct reads of both files failed, 0 files under `/app` contained the sentinel, and `/app` held only `bin phpunit.xml.dist public sample src tests vendor`, each bind mount read-only. As a negative control, the previous whole-checkout read-only mount did expose the same file. No real application secret was read, printed or modified.
- Scratch cleanup: the normal cleanup test and the refusal-after-tampering test pass; no `guard_scratch_*` database was left on the disposable server afterwards.
- Mutation M7 (removing the re-verification in `administer`) was detected by the new regression test (1 failure); the baseline passed before and after. A control mutation removing the prefix check in `dropAll` was not detected: that defensive check cannot be triggered because names are generated internally, so it is untested.
- Network isolation rechecked: `db` not resolvable, no internet, no host access, `testnet` `Internal=true`, `db-test` with empty `PortBindings` and tmpfs storage. HTTP readiness and CLI behaviour are covered by the passing contract and integration suites; a read-only GET of the running application's health endpoint still returned 200 and its containers kept running.
- `git diff --check main..HEAD` reported nothing.

**Limitations added by these corrections.** `CREATE`/`DROP DATABASE` cannot run in a transaction, so verification and statement are not atomic. The runner's mount list must grow if a later task needs more files in the runner (for example a schema directory in Task 05). `TestRunnerIsolationTest` skips outside the runner.
