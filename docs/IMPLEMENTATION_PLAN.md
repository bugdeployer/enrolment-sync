# Enrolment Sync — Incremental Implementation Plan

**Status:** Implementation in progress. Tasks 01–03 are merged; Task 04 (test infrastructure) is in review. Tasks 05–35 are pending.

**Basis:** Revised `docs/ARCHITECTURE.md` (round-2 review incorporated), existing `DECISIONS.md`, `docs/REQUIREMENTS.md`, and starter `docs/CONVENTIONS.md`. This plan breaks the architecture's eight stages into 34 small mandatory tasks and one optional task; it does not replace the brief or change the agreed business rules.

## 1. Implementation and review protocol

Implement the project in the order specified below. Each task must produce a small, independently testable change with a defined scope, acceptance criteria and proposed commit subject. Keep the implementation aligned with the approved architecture and business rules.

For each task:

1. Review the relevant requirements, architecture, decisions, conventions and existing code. Identify the intended file changes, dependencies, failure paths and test coverage before implementation.
2. Confirm the acceptance criteria and preserve any supplied tests. Propose additional edge cases where necessary. Run new tests against the existing implementation where a meaningful baseline exists.
3. Wait for approval before implementing the current task. Do not implement later tasks, refactor unrelated code, introduce speculative dependencies or change business rules without approval.
4. Run focused tests and relevant regression tests. Use real PostgreSQL for integration tests; do not substitute SQLite. Report the actual commands, results, changes, limitations and any outstanding decisions for review.
5. Stop at the review boundary. Do not commit, push or proceed to the next task without approval. Keep commits small and logically coherent; include the corresponding tests.
6. Record actual AI-assisted changes, corrections and verification results for `AI_USAGE.md`. Mark a task complete only after its acceptance criteria have been verified and the changes approved.

Each task defines **Scope**, **Acceptance**, and **Commit**. Acceptance criteria specify minimum required behaviours, not exhaustive test coverage. PHPUnit, PHP 8.4, PostgreSQL 16, React/TypeScript/Vite and the starter Compose structure remain the baseline. Use test-only entry points for incomplete internal features rather than shipping misleading production responses.

Revisit architecture only when a concrete contradiction, failing test, measured bottleneck or new requirement warrants a change. Record and obtain approval for any deviation from the agreed design.

## 2. Progress gates

| Gate | Tasks | Demonstrable outcome |
|---|---|---|
| G1 Foundation | 01–05 | Containers, health endpoint, CLI/test runner and explicit schema setup work |
| G2 Input pipeline | 06–11 | Parse and validate messy CSV lazily, with accurate diagnostics |
| G3 Classification | 12–16 | SQL staging, in-file classification and exact CLI dry run |
| G4 Persistence | 17–20 | Direct CLI import, safe writes, replay and concurrent correctness |
| G5 Web service | 21–28 | Private preview, read capability, guarded apply, receipt and rejects |
| G6 UI and verification | 29–34 | Usable React workflow, error recovery, benchmarks and clean-clone submission |
| Optional | 35 | MCP, only after mandatory requirements pass |

## 3. Foundation (G1)

### 01 — Initialize the runtime
- **Scope:** Extend starter Compose and build PHP 8.4 with PDO PostgreSQL, intl and mbstring; Composer PSR-4; PHP settings; Node 22/web and PostgreSQL 16 services. Private named storage volume, environment example and ignored secrets. Preserve starter conventions. No import logic.
- **Acceptance:** Verify runtime versions and extensions, DB readiness, configuration from environment and `memory_limit=128M`. Build from clean inputs. Set loopback exposure for API/web and restrict DB. Verify volume/bind mounts do not hide dependencies. Flag any unclear or conflicting source conventions for explicit review before adopting them.
- **Commit:** `build: configure php and postgres runtime`

### 02 — Initialize the HTTP API
- **Scope:** Add `public/index.php`, minimal request routing/response helpers, `GET /api/health` and error envelope. Wire API service and Vite proxy. No upload/import routes yet.
  - **Approved deferral:** the Vite proxy was not implemented in Task 02 because no Vite project exists until Task 29 (the scope text above was not met on this point). Task 29 must implement it. Health readiness uses a bounded DB connection check and exposes no credentials.
- **Acceptance:** Direct curl health returns JSON with 200 when ready; DB unavailable gives 503; unknown route 404; unsupported method 405 where applicable; no stack traces or raw DB messages. Verify actual local port.
- **Commit:** `feat: initialize http api and health endpoint`

### 03 — Initialize CLI and error boundary
- **Scope:** Add `bin/sync`, argument parsing, help, explicit exit behaviour and stderr-only diagnostics. Reserve `create-schema` and `import` for implementation in later tasks; unimplemented commands must not report success. Add safe bootstrap for warnings/deprecations and unexpected Throwable; configure PHP error output before processing.
- **Acceptance:** Help works; missing/invalid command, missing `--file`, unsupported format and malformed flags fail safely; injected warning does not pollute stdout. JSON mode fatal failure is nonzero, no misleading success JSON.
- **Commit:** `feat: initialize cli and error handling`

### 04 — Establish test infrastructure and database connection
- **Scope:** PHPUnit setup, fixtures, isolated test DB configuration, dedicated non-persistent PDO connection factory, UTC database sessions and finite connection timeout. Central dependency composition. Test runner must refuse destructive operations against a non-test database.
- **Acceptance:** Run one unit and one real PG16 integration test; connection failure is safely mapped; test DB guard works; independent connections can be opened. Document actual test command.
- **Commit:** `test: establish isolated integration test environment`

### 05 — Create permanent schema
- **Scope:** Implement `create-schema` with transactional SQL, common advisory-lock key, people/enrolments/import_runs constraints per architecture section 3. Configure explicit readiness-aware startup initialization separate from dry-run/import. No automatic destructive migration.
- **Acceptance:** Clean DB setup succeeds; repeated and concurrent setup succeeds; email and person/course uniqueness, FK, allowed role/status, nonblank and date checks reject invalid data; partial/incompatible schema errors are clear. Fresh DB without schema remains available for later dry-run tests.
- **Commit:** `feat: create enrolment schema and constraints`

**Gate G1:** demonstrate `docker compose up` readiness, health, CLI help and create-schema. Verify focused tests before starting ingestion.

## 4. CSV intake and validation (G2)

### 06 — Read bounded logical CSV records
- **Scope:** Implement a generator-based tokenizer/decoder reading fixed chunks; field-start, unquoted, quoted and after-quote states. Enforce 128 MiB file, 1 MiB record and 256-column provisional caps before excessive allocation. No SQL, normalization or headers yet.
- **Acceptance:** Quoted commas, doubled quotes, CRLF/LF/CR, multiline fields, trailing empty fields and cross-chunk boundaries; EOF inside quotes or ambiguous malformed syntax fails; oversized and comma-dense records fail without excessive memory. Missing/unreadable source and I/O errors are actionable. Use try/finally to close handles.
- **Commit:** `feat: stream and bound csv records`

### 07 — Map CSV headers and preserve row numbers
- **Scope:** Resolve required columns by exact header name, UTF-8 BOM at file start, extras ignored for import but kept for rejects. Distinguish unmappable row field-count failures from fatal structure. Implement trailing blank-record policy using pending count (not array).
- **Acceptance:** Reordered/extra headers, missing/duplicate required headers, header-only no-op, zero-byte failure, interior blank rows reported, trailing completely blank rows ignored, quoted empty and comma-only rows not ignored. Sample yields 36 logical data rows. Reject UTF-16/32 BOM and invalid header encoding clearly.
- **Commit:** `feat: map csv headers and logical row numbers`

### 08 — Normalize input fields
- **Scope:** Pure normalization helpers for ASCII email trim/lowercase, NFC name normalization and Unicode whitespace collapse, trim case-sensitive course codes, trim/lowercase role/status. UTF-8/NUL and byte-length safeguards before/after normalization. Preserve meaningful casing/punctuation; no silent repair/truncation.
- **Acceptance:** Uppercase/whitespace email, accented and decomposed names, apostrophes, whitespace-only names, course case difference, unsupported encoding/NUL and excessive lengths. Row errors stay diagnostics, not database exceptions.
- **Commit:** `feat: normalize enrolment input fields`

### 09 — Parse institution-local timestamps
- **Scope:** Implement strict `Pacific/Auckland` parser: `YYYY-MM-DDTHH:MM`, optional seconds and 1–6 fractional digits after seconds; local and UTC year bounds 0001–9999; UTC microsecond precision. Use transition-based gap/fold detection and strict calendar validation. No SQL.
- **Acceptance:** Normal summer/winter values, leap day, fractions, year boundaries, invalid calendar dates, missing seconds, offset/Z/space rejected, DST gap and fold rejected. UTC conversion exact and PG16-safe. Handle `getLastErrors() === false` correctly.
- **Commit:** `feat: validate and convert local timestamps`

### 10 — Validate rows and map diagnostic precedence
- **Scope:** One row validator with bounded field-specific diagnostics and CLI primary-reason selection; required fields, email, role, status, dates and date range. Q12/Q13 govern ordering and compatibility mappings. Unmappable/encoding errors have accurate internal codes.
- **Acceptance:** Every allowed CLI reason relevant to row validation; multi-defect rows follow precedence; all independent errors retained; equal start/end allowed; invalid enum maps to missing_field with precise internal reason. Sample row 5 invalid_email, row 10 missing_field. Invalid rows never become eligible candidates.
- **Commit:** `feat: validate rows with deterministic diagnostics`

### 11 — Compose the lazy input pipeline
- **Scope:** Connect reader, normalizer and validator through iterable contracts. Yield one normalized/validated or rejected result per logical row. No persistence. Expose an internal/test harness, not a new public CLI command.
- **Acceptance:** Early consumer termination does not read the whole file; all 36 sample records retained including invalid rows; 10k/50k/200k generated rows processed without collecting results; malformed tail fails; record actual PHP peak memory and RSS if available.
- **Commit:** `feat: compose lazy csv validation pipeline`

**Gate G2:** verify the complete input pipeline produces correctly typed valid or rejected results with accurate logical row numbers and bounded memory. All focused parser and validation tests must pass before SQL staging begins.

## 5. Staging and classification (G3)

### 12 — Stage validated rows in PostgreSQL
- **Scope:** Narrow ImportStore and PG adapter; dedicated session temp tables with ON COMMIT PRESERVE ROWS. Bounded multi-row inserts (500 rows or 2 MiB staged payload, provisional), prepared values, indexes after loading and ANALYZE. No raw CSV staging, no permanent writes.
- **Acceptance:** 36 staged records including invalid rows, correct null typed fields, no permanent row changes, flush before budget overflow, wide-row handling, temp table isolation between connections, cleanup on failure; test stage 200k without per-row inserts.
- **Commit:** `feat: stage import rows in bounded batches`

### 13 — Detect in-file role conflicts
- **Scope:** Set-based grouping over valid rows by normalized email/course; mark every row in multi-role groups. Invalid rows do not participate. No duplicate resolution yet.
- **Acceptance:** Sample 15/16 both conflict, role conflict across distant rows and uppercase email, invalid conflicting role excluded, all valid rows in group marked including repeated roles; no pairwise join explosion on skew.
- **Commit:** `feat: classify in-file role conflicts`

### 14 — Detect duplicates and in-file stale records
- **Scope:** Apply first-valid occurrence policy to remaining valid nonconflict keys. Use window ranking/first-value or equivalent set-based SQL. Preserve one result per input row.
- **Acceptance:** Interleaved repeats, equal/newer duplicates, older duplicate compared against first not latest, invalid first row, conflict-before-duplicate. Test heavy single-key skew and source row ordering.
- **Commit:** `feat: classify duplicate and stale source rows`

### 15 — Calculate enrolment differences against stored data
- **Scope:** Resolve people identity then stored enrolment by person/course. Classify create, update, unchanged and stale; equal-version differing attributes skip. Materialize one diff row per logical input line. Implement absent-schema equivalent empty reads and incompatible partial-schema error. No permanent writes.
- **Acceptance:** Empty/no-schema yields identical create classifications; existing older/newer/equal versions, role change, timestamp-only update, unchanged same data; invalid/conflicts unchanged; absence never schedules deletion.
- **Commit:** `feat: calculate enrolment differences`

### 16 — Implement read-only CLI dry run
- **Scope:** Shared preview orchestration with REPEATABLE READ READ ONLY classification and pre-created temp tables. Materialize results, end transaction, use bounded keyset result retrieval and compact streaming JSON/text. Person-plan details land next; CLI enrolment classifications must already be complete. Never create schema from dry run.
- **Acceptance:** Exact sample JSON: 36 rows, 32 create, 2 skip (5/10), 2 conflict (15/16). Full golden fixture independently specified, not generated from implementation. Fresh no-schema DB and empty initialized DB byte-identical; existing-record cases; header-only rows:[]; fatal parsing leaves stdout empty. Compare persistent schema/data/sequences before/after. Run 200k valid/duplicate/invalid dry runs under 128M.
- **Commit:** `feat: implement read-only cli dry run`

**Gate G3:** show the mandatory CLI dry-run contract working on the required runtime. Protect it with regression tests during every later change. Do not expose direct writes until the persistence gate is complete.

## 6. Person resolution and transactional persistence (G4)

### 17 — Resolve person versions and warnings
- **Scope:** Build one person plan per eligible email, only from enrolment create/update/unchanged rows; maximum eligible timestamp, deterministic first-row tie, existing equal/newer version wins. Separate structured warnings and person counts; integrate into preview snapshot without changing CLI enrolment action shape.
- **Acceptance:** One person across many courses, stale/invalid/conflict rows cannot contribute, highest timestamp wins, equal timestamp name disagreement warns, newer identical names advance watermark, enrolment unchanged may still update person. One candidate per email even at 200k skew.
- **Commit:** `feat: resolve person versions and name conflicts`

### 18 — Persist the verified import plan
- **Scope:** Implement set-based separate creates and guarded updates for people then enrolments; verify counts and identities, no per-row queries. Internal transactional apply path only, no public direct import until next task adds locking. Fail atomically on unexpected outcome.
- **Acceptance:** Valid creates/updates, stale and unchanged never written, missing enrolments retained, injected failure between people/enrolment writes rolls back business data, constraint failure rolls back. Test guarded conditions and row counts; acknowledge failed sequence advances.
- **Commit:** `feat: persist import plans atomically`

### 19 — Serialize apply and expose direct CLI import
- **Scope:** Stage and within-file classify outside lock. BEGIN READ COMMITTED, common transaction advisory lock, finite timeout, fresh persisted reads, recalculate, apply, commit, then stream result. Direct CLI needs no token; require complete schema. Map lock/SQL failures; distinguish unknown commit outcome.
- **Acceptance:** Two independent processes with overlapping records, both execution orders, stale data never overwrites newer; disjoint imports safe though serialized; lock wait bounded; rollback and lock release; import with missing schema actionable; kill before commit no partial data. Exact JSON or text after commit.
- **Commit:** `feat: serialize concurrent cli imports`

### 20 — Verify replay and direct-import recovery
- **Scope:** Add end-to-end persistence, dry-run and replay/failure regression tests. Fix defects found with focused commits if needed; do not weaken fixtures to pass. Capture actual row versions/sequence states on replay; direct CLI unknown commit recovery via fresh preview.
- **Acceptance:** Same file twice leaves business state, row versions and replay sequence counters unchanged; header-only no-op; stale input no overwrite; malformed tail no writes; confirmed commit followed by output error reports committed outcome on stderr where possible. Run 200k CLI create/apply/replay with measurements.
- **Commit:** `test: verify import replay and failure recovery`

**Gate G4:** CLI is a complete working importer independently of HTTP and React. Demonstrate fresh preview, apply, replay, stale update and concurrent protection. If time is constrained, protect these completed requirements and finish the mandatory web/API path before optional work.

## 7. Web preview and apply (G5)

### 21 — Intake HTTP uploads into private storage
- **Scope:** Multipart request validation; upload errors and size limits; random private paths outside webroot; bounded transfer and exact byte hash. No import side effects. Temporary upload intake stays internal until preview endpoint is complete. Do not trust filenames or Content-Length alone.
- **Acceptance:** Valid upload stored privately; missing/invalid/oversized request rejected (413 for cap); path traversal filename harmless; short write/read errors safe; no DB business writes; failed upload cleaned. Verify actual PHP and proxy limits.
- **Commit:** `feat: accept csv uploads into private storage`

### 22 — Store preview rows and bounded offset indexes
- **Scope:** Materialize detailed row NDJSON once after read-only transaction, plus all/action fixed-width offset indexes and small manifest/summary. Write files incrementally, publish manifest last by atomic rename. Implement bounded index seeking and cursor pagination.
- **Acceptance:** Stable line order, correct action filtering, first/last/empty pages, 100-row and 1 MiB response caps, continuation cursor, invalid index/offset safe error, incomplete/corrupt files rejected, 200k rows without in-memory offset array or duplicate payload sets.
- **Commit:** `feat: persist and paginate immutable preview results`

### 23 — Build safe rejects export
- **Scope:** Re-read retained original CSV through same reader, merge ordered skipped/conflict line numbers with bounded diagnostics. Preserve extra fields where representable, non-colliding metadata headers, explicit formula neutralization and invalid-byte representation as documented. Stream CSV with checked writes.
- **Acceptance:** Invalid, stale, duplicate and conflict rows included; accepted warnings excluded; original logical numbers and extra columns preserved; quotes/newlines/formula-like cells safe under documented policy; invalid text does not crash; 200k rejected rows bounded. Document that sanitized values may differ from original and require correction before reimport.
- **Commit:** `feat: stream rejected rows into safe csv export`

### 24 — Fingerprint a reviewed plan
- **Scope:** Incremental canonical hash including file/policy, ordered enrolment classifications and normalized before/after values/versions, person-plan values and stable codes. Explicit null/UTC precision/field order and bytewise email ordering; exclude diagnostic prose/IDs/wall clock.
- **Acceptance:** Repeat same plan produces same digest; unrelated record change leaves it unchanged; affected value/version or meaningful warning changes alter it; wording alone does not; order deterministic; bounded memory. Hash exact source bytes as actually read.
- **Commit:** `feat: fingerprint reviewed import plans`

### 25 — Expose preview, rows and rejects endpoints
- **Scope:** `POST /api/imports/preview` uses shared preview core and private artifacts; random 128-bit read ID and independent 256-bit apply secret, digest-only storage. GET rows and rejects using read capability, no cookies/sessions, TTL and safe error envelope. Consult architecture section 6 for exact route/response names.
- **Acceptance:** Curl-only upload returns summary/IDs, rows and filters match CLI, rejects downloads with attachment headers, expired/invalid IDs fail cleanly, apply secret not in URL/logs, no persistent DB changes. Origin checks for browser mutations and loopback exposure. No apply endpoint until task 26.
- **Commit:** `feat: expose preview and reject download api`

### 26 — Apply only the reviewed plan and write receipt
- **Scope:** Implement confirmed apply endpoint. Verify read ID and apply secret, expiry/file hash; stage outside lock, recheck receipt/expiry after lock, recalculate fingerprint, reject mismatch; persist via shared apply path and atomic import_runs receipt. Return original summary for matching receipt, no second business write. Reuse preview files after commit.
- **Acceptance:** Valid token applies once; read ID alone/wrong secret denied; changed file or affected DB plan refused; unrelated DB change allowed; expired unused token refused; simultaneous use of same token commits once; receipt rollback on failure; matching receipt can be returned even if artifacts missing. Test independent connections.
- **Commit:** `feat: apply reviewed previews with atomic receipts`

### 27 — Recover status and clean up expired previews
- **Scope:** Simple status lookup by read capability, committed receipt or unconfirmed; no extra locks or polling. TTL plus grace cleanup, retained count and free-space limits as best effort; receipt cleanup under common writer lock, never during dry run. Gracefully handle missing artifacts. No shared admission slots, reservation ledger or filesystem leases.
- **Acceptance:** Network lost immediately after commit → receipt lookup returns committed summary; absent receipt never claims rollback; DB unavailable unknown; expired read/apply and cleanup behave as documented; partial files reclaimed; valid previews/receipts remain safe within retention. Test disk/write failures and retained-count behaviour; document cleanup race limitation.
- **Commit:** `feat: recover import outcomes and expire artifacts`

### 28 — Verify HTTP contracts and bounded runtime
- **Scope:** Real HTTP contract tests for preview/filter/reject/apply/status, error mapping and request limits. Configure bounded workers, finite request/proxy/DB timeouts, direct loopback API access, typed API response schema. No new business logic.
- **Acceptance:** Full curl workflow without cookies; row errors successful preview; malformed file 422, oversize 413, stale preview 409, busy/DB unavailable retryable error, expiry 410 when known; two concurrent real requests safe; third request may queue (not promised immediate 503). Verify actual worker count and large upload path.
- **Commit:** `test: verify http import contracts and recovery`

**Gate G5:** demonstrate API from curl without React. Confirm shared core, all required operations and safe retries. The frontend now consumes an already tested contract.

## 8. React and final verification (G6)

### 29 — Initialize React and typed API client
- **Scope:** Strict React/TypeScript/Vite scaffold and minimal layout; typed fetch client and API error handling. No global store, routing or elaborate design system. Implement the Vite proxy for `/api` to the API service (deferred from Task 02); it does not exist yet and is not to be "reused".
- **Acceptance:** Build/typecheck; health/readiness error shown; safe React rendering, no raw HTML; typed responses and unknown errors handled. No real business logic duplicated in browser.
- **Commit:** `feat: initialize react import interface`

### 30 — Build upload and preview experience
- **Scope:** File input, upload state, preview counts, detailed rows, action filters, cursor paging, person changes/warnings and before/after values. Keep bounded page data only; cancel stale reads and ignore late responses.
- **Acceptance:** Sample upload shows 32/2/2 counts; filters and navigation correct; rejected and conflict reasons clear; invalid/oversize file actionable; loading and retry controls work. No apply logic yet.
- **Commit:** `feat: display enrolment import previews`

### 31 — Build apply, result and rejects UI
- **Scope:** Confirm apply, keep secret out of URLs, disable duplicate submission while in flight, show receipt-confirmed counts and streamed rejects link. Stale preview regeneration and manual status recovery on uncertainty; never automatically replay mutations. No polling/progress infrastructure.
- **Acceptance:** Upload→preview→apply→committed result→download; stale preview instructs regenerate; failed apply re-enables controls safely; lost response triggers manual status action, not automatic retry; missing result files still show receipt counts; no false success.
- **Commit:** `feat: complete import apply and result workflow`

### 32 — Benchmark volume and skew
- **Scope:** Deterministically generate 10k/50k/200k fixtures; valid unique, all duplicates, role conflicts, invalid rows, one person many courses, many people one course, wide accepted records and substantial existing DB. Measure CLI preview/apply/replay and HTTP preview/apply. Record environment, seed, row counts, per-phase times, PHP peak, process RSS, SQL plans/temp spill and disk usage.
- **Acceptance:** Required 200k workload completes at `memory_limit=128M` on actual PHP8.4/PG16; exact counts/classification verified; memory growth assessed, 80 MiB target treated as provisional; no per-row SQL or quadratic joins. Tune only measured bottlenecks; rerun regression fixtures. Never claim unexecuted benchmark results.
- **Commit:** `test: benchmark bulk imports and memory bounds`

### 33 — Run fault and concurrency acceptance tests
- **Scope:** Consolidate stress evidence across parser, SQL, API and lifecycle. Two independent overlapping/disjoint operations, same token race, lock timeout, malformed tail, invalid encoding, oversized input, DB outage and injected transaction failure, short output write, post-commit disconnect, expired/missing preview, disk capacity and cleanup. Fix specific defects in separate regression commits.
- **Acceptance:** No partial business writes; no stale overwrites; no replay mutation; known failures actionable and uncertain commits not misreported; resource cleanup verified where observable. State any unavailable fault simulation or remaining limitations. No fabricated results or production guarantees.
- **Commit:** `test: verify concurrency and failure containment`

### 34 — Finalize delivery and verify a clean checkout
- **Scope:** README setup, UI/API/CLI commands, tests, configuration, benchmarks/limitations; root DECISIONS.md with new assumptions from architecture section 11; honest AI_USAGE.md with actual review/correction evidence; ensure required deliverables and no secrets/uploads/vendor artifacts. Preserve genuine small Git history. Test clean clone/volume, not just existing dev state.
- **Acceptance:** Reviewer can follow README from clean checkout, `docker compose up` works, schema and test commands documented, exact sample dry run and UI flow pass. Cross-check original brief, note unresolved snapshot/reason-code/temp-staging interpretations and any actual unverified tests. Verify repository sharing, reviewer access and submission instructions before delivery.
- **Commit:** `docs: finalize setup decisions and verification evidence`

**Gate G6:** Mandatory project complete only when the explicit deliverables are present and verified. UI polish, optional MCP and more defensive infrastructure must not displace required functionality.

## 9. Optional task (after mandatory gates)

### 35 — Add MCP adapter
- **Scope:** Small stdio adapter calling existing preview/apply service; token pair or combined opaque capability, same retained-file and fingerprint rules. No separate implementation or extra database.
- **Acceptance:** Preview returns token; apply without valid same-file token denied; changed source/plan refused; token replay returns receipt, exact same business rules as HTTP/CLI. Protocol stdout kept free of diagnostics.
- **Commit:** `feat: expose optional mcp import tools`

## 10. Agent prompt template (one task only)

```text
Read docs/REQUIREMENTS.md, docs/DECISIONS.md (or its current location),
docs/ARCHITECTURE.md, docs/CONVENTIONS.md and docs/IMPLEMENTATION_PLAN.md.
The original brief is primary; report contradictions and do not silently change policies.

Current task: [ID and title].
Implement ONLY its scope and acceptance criteria. Inspect current code and tests first.
First report intended files, dependencies, failure paths and planned tests; wait for
explicit approval. Do not weaken or rewrite supplied tests
without approval. Run focused and relevant regression tests on the required versions.
Do not implement future tasks, change unrelated code, add speculative dependencies,
commit, push, or claim tests/benchmarks you did not actually run.

After implementation, report the changed files, actual commands/results, remaining
limitations, and summarize the execution flow and important failure paths for code review. Highlight
any deviation or newly required decision. Stop for code review and approval.
```