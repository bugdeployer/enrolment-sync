# Enrolment Sync — Architecture

**Status:** Revised implementation baseline — independent design review incorporated. Implementation is in progress (foundation, HTTP health endpoint, CLI infrastructure and test infrastructure, Tasks 01–04); the import behaviour and its acceptance tests are pending.

**Scope:** Required coding challenge deliverables; optional MCP integration is deferred until the core is verified.

**Risk objective:** Keep memory bounded, prevent partial business writes, and make overload and ordinary failures actionable. Low residual risk is an acceptance target, not a benchmark result. This is a single-host challenge application, not an HA production service.

This document translates `docs/REQUIREMENTS.md` and `DECISIONS.md` into a concrete implementation design. The original challenge brief and starter conventions remain authoritative for explicit requirements. Where this document introduces a new implementation choice, it is a proposal, not an additional requirement from Moodle.

## 1. Architecture overview

Use a small PHP application with a shared import core, a PostgreSQL persistence adapter, and thin CLI and HTTP entry points. React is a separate presentation client, not a second implementation of the import logic.

A lightweight layered architecture with selected ports and adapters is sufficient. A full domain-driven design framework, separate microservices, queue infrastructure, event bus and generic repository framework would add complexity without solving a current requirement.

PHP owns input parsing, normalisation, validation, orchestration and diagnostic mapping. PostgreSQL owns bulk grouping, joins, diff calculation and transactional writes. SQL is part of the implementation of the shared import core's policies, not an independent business rules engine.

```mermaid
flowchart TD
    UI[React / TypeScript] --> HTTP[HTTP API]
    CLI[PHP CLI] --> CORE[Import service]
    HTTP --> CORE
    MCP[Optional MCP adapter] -.-> CORE
    CORE --> CSV[CSV reader and row validator]
    CORE --> STORE[PostgreSQL import store]
    CORE --> PREVIEW[Private preview storage]
    STORE --> TEMP[Session temporary tables]
    STORE --> DB[(Permanent PostgreSQL tables)]
    CORE --> RESULTS[Bounded result reader and formatters]
```

The composition root creates the database connection and injects dependencies into the import service. There is no global mutable state. HTTP controllers and CLI commands must not issue import SQL or independently classify rows.

### Key design choices

| Area | Choice | Rationale |
| --- | --- | --- |
| Backend | PHP 8.4, Composer PSR-4, PDO PostgreSQL | Small, explicit and easy to inspect; no need for a full framework |
| Frontend | React, TypeScript strict mode, Vite | Required stack; one import screen with filtered previews |
| Storage | PostgreSQL 16 | Required; efficient set-based analysis and ACID transactions |
| CSV processing | Generator pipeline with byte- and row-bounded transfers | Keep PHP working memory independent of total row count |
| Resource admission | Bounded HTTP workers; documented CLI concurrency envelope | Avoid extra coordination; measure aggregate resource use |
| Concurrency | One exclusive transaction-scoped import lock | Simple correctness for overlapping enrolments and shared people |
| Preview | Private file-backed results, separate read identifier and apply secret | No long-lived database transaction or persistent preview rows |
| Testing | PHPUnit with real PostgreSQL integration tests | Verify SQL and database behaviour, not just mocked interactions |

## 2. Project layout and responsibilities

```text
bin/
  sync                       CLI entry point
public/
  index.php                  HTTP front controller
src/
  Bootstrap/
    Composition.php          Explicit dependency construction for HTTP and CLI (replaces the planned root bootstrap.php)
  Import/
    ImportService.php        Orchestrates preview and apply
    ImportStore.php          Narrow persistence contract
    Action.php               create/update/unchanged/skip/conflict
    Diagnostic.php           Detailed internal validation/error representation
    RowValidator.php         Field validation and precedence
    Normalizer.php           Email, names, course, role, status
    LocalTimestampParser.php Strict Auckland local time to UTC
    CsvReader.php            Logical records, headers, original input
    ImportResult.php         Summary and bounded result access
  Infrastructure/
    Database/
      ConnectionFactory.php
      PostgresImportStore.php Staging, classification, diff and persistence SQL
    Files/
      PreviewStore.php       Private artifacts, metadata and token lifecycle
  Delivery/
    Cli/                     Arguments, text/JSON output and exit codes
    Http/                    Routing, request validation and responses
database/                   Permanent schema SQL
web/
  src/
    api/                     Typed HTTP client
    features/import/         Upload, preview, apply, results
    components/              Reusable UI primitives only as needed
tests/
  Unit/
  Integration/
  Contract/
  Fixtures/
  Performance/
docs/
  REQUIREMENTS.md
  ARCHITECTURE.md
  CONVENTIONS.md
sample/
DECISIONS.md
AI_USAGE.md
README.md
composer.json
docker-compose.yml
```

`database/` contains the permanent schema SQL; schema creation is invoked through `bin/sync create-schema` and the setup process. The tree is illustrative: split classes only when their responsibilities warrant it. Keep SQL close to the PostgreSQL adapter (separate named SQL files are fine if queries become difficult to read).

### Dependency rules

- `Delivery` depends on the import service and result types; it does not own rules.
- `ImportService` depends on the narrow `ImportStore` contract and preview storage, plus concrete pure helpers. Do not create an interface for every class.
- `PostgresImportStore` implements bulk operations and encapsulates PDO, transaction management and SQL. It must not depend on HTTP or CLI code.
- The import service coordinates the order of operations. The adapter implements the SQL portions of that order, tested against the same policy matrix below.
- React never decides whether a row is valid or eligible. It renders the server's results.

The store contract should expose meaningful operations such as `stageBatch`, `classifyWithinFile`, `calculateDiff`, `readResults`, `applyPlan` and transaction/lock scopes. Avoid a CRUD interface per table: the primary use case is a set-based import, not independent row edits.

## 3. Data model

### Permanent data

The schema below describes the business fields and invariants; consult the original brief for any additional explicit schema conventions before implementing the actual schema.

| Table | Fields | Constraints |
| --- | --- | --- |
| `people` | `id` BIGINT identity, `email` TEXT, `first_name` TEXT, `last_name` TEXT, `source_updated_at` TIMESTAMPTZ | PK id; unique non-null email; names non-null and non-blank |
| `enrolments` | `id` BIGINT identity, `person_id` BIGINT, `course_code` TEXT, `role` TEXT, `starts_at` TIMESTAMPTZ, `ends_at` TIMESTAMPTZ, `status` TEXT, `source_updated_at` TIMESTAMPTZ | PK id; FK person; unique (person_id, course_code); all business fields non-null; allowed roles/statuses; ends_at >= starts_at |
| `import_runs` | `token_digest` TEXT, `preview_digest` TEXT, `file_hash` TEXT, `applied_at` TIMESTAMPTZ, `retain_until` TIMESTAMPTZ, `summary` JSONB | PK token_digest; unique preview_digest; non-null fields; bounded atomic commit receipt |

The role constraint permits student, teacher and assistant; status permits active and suspended. Add non-blank checks for email and course code. All timestamps are stored as instants; set database sessions to UTC and serialize timestamps in UTC. Use prepared statements for dynamic values. Enforce compatible byte limits on permanent business fields so future reads remain bounded; validate dates before binding.

```mermaid
erDiagram
    PEOPLE ||--o{ ENROLMENTS : has
    PEOPLE {
        bigint id PK
        text email UK
        text first_name
        text last_name
        timestamptz source_updated_at
    }
    ENROLMENTS {
        bigint id PK
        bigint person_id FK
        text course_code
        text role
        timestamptz starts_at
        timestamptz ends_at
        text status
        timestamptz source_updated_at
    }
```

There is no separate courses table: course code is the only supplied course property. Introduce a course entity if a course catalogue becomes a requirement. Unique indexes on email and (person_id, course_code) support the principal joins. Do not add indexes speculatively; inspect query plans on large input first. An index on `import_runs.retain_until` supports receipt cleanup if needed.

Person and enrolment source timestamps are independent (Q8/Q10). Missing enrolments are retained (Q1–Q4). Never issue deletion or suspension operations based on absence. Avoid automatic update timestamps on unchanged records and avoid sequence-generating insert attempts for known existing rows on replay. Idempotency refers to business state; a new, independently confirmed web preview may create a new operational receipt without altering people or enrolments. PostgreSQL sequence advances on failed creates are not rolled back; do not claim that a failed write transaction preserves sequence counters. Dry runs must never advance them.

### Session-scoped staging

Use one non-persistent PDO connection per operation. Create temporary tables with `ON COMMIT PRESERVE ROWS` before staging, so they remain available across staging and final preview/apply transaction boundaries. Clean up on success or failure; closing the dedicated connection is the final safeguard. Qualify permanent table references and keep temporary names distinct.

| Temporary relation | Purpose |
| --- | --- |
| `stage_rows` | Row number (PK), nullable normalised fields, bounded validation details, preliminary action/reason |
| `stage_diff` | One row per input record, final action/reason, diagnostics and relevant old/new enrolment values |
| `stage_person_plan` | One row per eligible email, canonical proposed name and timestamp, old values, warnings and create/update/no-op decision |

Stage rows must permit invalid values and repeated business keys. Only fully valid rows participate in grouping and typed timestamp comparisons. An index on valid staged `(email, course_code, role, line)` is a reasonable starting point; index person candidates if query plans justify it. Run `ANALYZE` on populated staging relations before large joins; PostgreSQL autovacuum cannot analyze temporary tables [PG3]. Avoid self-joins that create a pair for every duplicate, correlated scans per row, and unbounded `array_agg` or `json_agg` of rows/warnings for a person or key. Store diagnostics as bounded per-row values or individual rows, not a large per-group aggregate. Do not stage raw CSV records. HTTP retains the original immutable file privately; reconstruct rejects by merging a second sequential scan with ordered rejected row numbers. CLI needs no retained copy for ordinary output. Use a grouped key set and window ranking (or equivalent) with one result per input row; join only to unique identity keys.

## 4. Shared import pipeline

The same sequence runs for CLI, HTTP and optional MCP. A preview never invokes permanent write operations.

1. Open the source and validate the CSV header. Resolve required columns by name. Treat structural failures as file-level errors.
2. Read logical CSV records incrementally, assigning one-based data row numbers excluding the header. Retain the original HTTP input for rebuilding rejects, not a second copy of every raw record in staging. Use a CSV reader that handles quoted commas, escaped quotes, multiline fields and malformed quoting; do not use `explode(',')` or silently accept unclosed quotes. A fatal parsing error aborts before permanent writes.
3. Normalise and validate each row in PHP. Check required values after normalisation, use Unicode NFC for names, apply the email/course/role/status policies from `DECISIONS.md`, and parse Auckland local timestamps strictly. Reject DST gaps and folds; a formatting round trip alone cannot detect folds. Use the explicit grammar and range in section 7.2. Compare UTC instants and allow equal start/end.
4. Consume validated or rejected rows lazily into staging in row- and byte-bounded batches. The reader, normaliser and validator expose iterable/generator contracts; no stage materialises the input. The writer flushes synchronously before requesting more rows. Do not remove invalid rows from reporting.
5. For valid rows, group by email and course and mark every row in a multi-role group `conflict / role_conflict_in_file`.
6. For remaining valid rows, identify the first occurrence of each email/course/role group by row number. Compare later rows to that first occurrence, not to the preceding or newest row. Mark duplicates and older duplicates as skips.
7. Join eligible rows to `people` and `enrolments` to classify stored-record changes. Resolve enrolment actions first; then choose person candidates only from eligible creates, updates and unchanged rows.
8. Resolve person information per Q8: highest eligible source timestamp, lowest row number for ties when accepting a new version, existing name wins when stored version is equal or newer. Advance the person watermark for newer accepted information; collect name warnings separately.
9. Produce a stable ordered diff and summary. Preview returns the plan without applying it. Apply recalculates the database-dependent part under the exclusive lock and persists the verified plan.

Implement steps 5–8 using grouping, window functions or joins over staging, not repeated per-row database calls. Keep the plan materialised in temporary relations so reporting and persistence use the same classification results.

### Classification matrix (first applicable rule wins)

| Condition | Action | CLI reason |
| --- | --- | --- |
| Recoverable structural row error (unmappable record) | skip | missing_field (compatibility mapping) |
| Missing required value | skip | missing_field |
| Invalid email | skip | invalid_email |
| Unsupported role, then unsupported status | skip | missing_field (compatibility mapping) |
| Invalid timestamp, including ambiguous/nonexistent local time | skip | bad_date |
| End before start | skip | ends_before_start |
| Valid rows in a conflicting role group | conflict | role_conflict_in_file |
| Later duplicate, timestamp older than first | skip | stale_source |
| Later duplicate, timestamp equal or newer | skip | duplicate_in_file |
| No existing enrolment | create | ok |
| Existing enrolment newer than incoming | skip | stale_source |
| Equal timestamp, different enrolment attributes | skip | stale_source (compatibility mapping) |
| Equal timestamp, same enrolment attributes | unchanged | ok |
| Incoming enrolment newer, including timestamp-only change | update | ok |

Recoverable structural row errors are identified before field validation where the record cannot be mapped reliably. For mappable records with multiple failures, Q12 defines precedence (missing, email, role, status, timestamp, range). Preserve all independent diagnostics. Successful update/unchanged use of `ok` and stored-record use of `stale_source` extend the brief's empty-database examples; the equal-timestamp and unsupported-value mappings are acknowledged in Q13.

Person warnings do not change enrolment eligibility. An unchanged enrolment remains unchanged in the CLI; any associated person change is separately visible in the detailed preview/result. Rejects include all skipped and conflicting records (including stale and duplicate rows, clearly labelled), with original fields where representable, row number, reason and actionable diagnostic; name warnings on accepted rows are shown separately. A timestamp-only update is labelled as such in the detailed preview, not reclassified as unchanged. See section 5 for the export policy.

## 5. Preview, apply and transaction boundaries

### Preview or CLI dry run

- Parse and stage the exact input on the operation's dedicated connection. Create all temporary relations and indexes needed for classification before the preview transaction, with `ON COMMIT PRESERVE ROWS`.
- Detect the application schema using schema-qualified catalog checks. If all application tables are absent, a dry run (and HTTP preview if invoked independently of startup) compares against empty temporary equivalents of the business tables. If only part of the schema exists or its shape is incompatible, return a clear schema error. Real apply requires the complete schema. Never create permanent objects implicitly from preview or import code.
- Begin `REPEATABLE READ READ ONLY` for database-dependent classification. Populate the already-created temporary diff and person-plan tables using DML; no temp DDL, index creation or TRUNCATE inside this transaction. Read all permanent state needed for the plan within this snapshot.
- Commit the read-only transaction, retaining the materialised temporary results. Calculate the summary and fingerprint and write output artifacts afterward, using only these results, not fresh queries against permanent tables. No transaction is held open during disk serialization or user review.
- CLI dry run returns results without persistent DB writes, schema creation, sequence consumption or token creation. HTTP preview writes private artifacts and issues an apply secret, but does not write permanent database records. Close the connection when the results have been consumed.

### Confirmed apply or direct CLI import

```mermaid
sequenceDiagram
    participant A as Import A
    participant DB as PostgreSQL
    participant B as Import B
    A->>DB: BEGIN READ COMMITTED
    A->>DB: Exclusive advisory lock
    B->>DB: BEGIN and request same lock
    Note over B,DB: B waits
    A->>DB: Recalculate diff and validate token
    A->>DB: Apply people, enrolments and commit receipt
    A->>DB: COMMIT (releases lock)
    DB-->>B: Lock acquired
    B->>DB: Read fresh committed state and recalculate
    B->>DB: Apply if eligible; otherwise reject stale preview
```

Staging, byte hashing and within-file classification take place before acquiring the lock. Then:

1. For token-based apply, validate identifier/secret, check any existing receipt and reject an expired or incomplete preview before expensive work. A matching receipt may be returned without writing, even if preview files are missing; validate both digests against the receipt. Parse the retained immutable input and check its exact hash before taking the lock. Direct CLI imports require no token. Real apply requires a complete application schema.
2. Begin `READ COMMITTED` on the staging connection. Acquire `pg_advisory_xact_lock` using the common application key, with finite lock, statement and idle-in-transaction timeouts. Recheck the receipt, token expiry and schema as applicable after acquiring the lock. Only then read current permanent data. All cooperating writers, including explicit schema creation, use this key.
3. Recalculate the database-dependent diff and person plan. For token-based apply, compute the canonical fingerprint from this fresh plan and compare to the reviewed preview. Abort with stale-preview error if different. Direct CLI applies use the fresh plan directly. Keep the lock-held work limited to final comparison, persistence and receipt; no large file output here.
4. Insert new people and update existing people only when their source version is strictly newer. Apply enrolments using the same guarded version rule. Use separate set-based insert and update statements for planned creates and updates. Deduplicate the person plan to one candidate per email and resolve person IDs by joining the canonical email after persistence.
5. Compare affected row counts and identities as necessary against the plan without returning unbounded result sets. Unexpected write outcomes or constraint errors abort the whole transaction. For token-based apply, insert the receipt with token digest, preview digest, file hash, bounded summary and retention deadline atomically with business writes.
6. Commit and release the lock. Return success only after confirmation. Reuse the preview artifacts for result display when present; a committed receipt is sufficient to recover the summary if artifacts are lost. Direct CLI streams the materialised plan after commit. Close staging connection and file handles on every path.

READ COMMITTED gives post-lock statements a fresh snapshot. The exclusive advisory lock prevents cooperating import writers from intervening during the final comparison and apply. It does not protect against unrelated direct SQL writers; this application assumes it is the only enrolment writer. See Q16 for the trade-off.

### Preview storage, apply receipts and result artifacts

Use a private named volume for the single-host deployment, outside the document root. No PHP sessions, cookies, caller-binding column or per-preview filesystem leases. The preview response returns two distinct capabilities:

- `preview_id`: random 128-bit identifier for read access to rows, rejects and status. It is sensitive because the preview contains personal data; store its SHA-256 digest as the directory key and receipt lookup key. Never use a client-supplied path.
- `apply_token`: independent random 256-bit secret, sent only in the apply POST body (or a documented authorization header). Store only its SHA-256 digest and compare using a constant-time comparison. Read access alone never authorizes apply. Return the secret once with preview creation; do not place it in URLs or logs.

This is a local, unauthenticated challenge API, not a multi-user authorization system. Anyone with the read capability can see that preview. Restrict exposure and document the limitation. The optional MCP adapter may use the same pair or a combined opaque token, backed by the same rules.

**Private artifacts and pagination.** Copy the uploaded bytes into a randomly named private file using bounded I/O. Hash the exact stream consumed by the parser on both preview and apply; refuse a mismatch. Store a small manifest containing digests, file hash, policy version, fingerprint, counts and expiry. Publish the manifest last by same-filesystem atomic rename; until then the preview is incomplete and cannot be used. Check all writes, closes and renames. Atomic publication is not a power-loss durability guarantee.

Store each detailed row once in a newline-delimited JSON file, in logical line order. During generation append its byte offset to one fixed-width ASCII offset index for all rows and one for its action (e.g. 20 decimal digits plus newline). This gives filtered and unfiltered random access without duplicate row payloads or thousands of small page files. Validate index/offset bounds, seek to the requested index position, read only bounded rows, and return a next-position cursor. Limit a response to 100 rows and 1 MiB of encoded JSON, including envelope; stop before the byte cap and return the next position. The frontend can remember previous positions. Each individual detail must fit the per-row output budget; never silently truncate business values. Use at most one record and one offset in memory while building indexes; no giant in-memory offset arrays. A missing/corrupt artifact is an explicit delivery error. Keep the implementation small; test seeking, filtering, first/last pages and large fixtures.

**Fingerprint.** Incrementally hash a canonical fixed-field, length-prefixed representation of the file hash, policy version, row line/action/reason, relevant normalized before/after enrolment values and version timestamps, and person-plan before/after values and versions. Use source line order and `ORDER BY email COLLATE "C"` for person plans. Include stable warning/diagnostic codes and associated structured values when meaningful to the reviewed plan, not human-readable wording. Exclude generated IDs, request IDs and wall-clock fields. Use canonical UTC microsecond precision, explicit nulls and fixed key order. The reviewed plan must not change because wording changed; changing affected values even without advancing a timestamp should change the fingerprint. This is stronger than timestamp-only hashing but does not provide protection from non-cooperating writers racing the transaction. Read in bounded keyset batches. Do not aggregate the full dataset into a SQL string or PHP array. Incompatible policy versions require a new preview.

**Receipt and recovery.** Use a configurable 60-minute apply TTL, then a 24-hour result/cleanup grace period measured from preview expiry. An expired preview cannot initiate a write. A matching existing receipt may be returned as historical success during retention, including after the apply TTL. The receipt is authoritative for the committed summary, not a current database snapshot. Repeated applies with the same valid secret return the receipt or a retryable busy response while the lock is occupied. A different secret is refused. `GET status` looks up the receipt by preview digest: if present, return `committed`; if not, return `unconfirmed` for a known preview. Absence never proves rollback; a transaction may still be running. If neither receipt nor preview exists, return not found (or expired if known), not a claim that no writes occurred. If the DB is unavailable, return an unavailable/unknown outcome. Offer manual status check or a fresh preview; never automatically repeat an uncertain apply. Re-previewing uses fresh stale-data rules, and any subsequent apply recomputes under the lock. Direct CLI has no receipt and must report uncertainty if commit cannot be confirmed.

**Rejects.** Generate `rejects.csv` once per HTTP preview by re-reading the retained file with the same deterministic reader and merge-joining the ordered skipped/conflicting line numbers and diagnostics from staging. Do not retain raw fields for every row in the DB. Preserve all original header columns, with appended reserved diagnostic names (`_line`, `_reason`, `_diagnostics`; suffix deterministically if a source header already uses one). Recoverable rows with too few fields may be padded for export; surplus fields must be retained in a separately labelled bounded diagnostic representation rather than silently dropped. Invalid bytes must have an explicit escaped representation. Reconstructed rows are for correction, not an exact byte-for-byte copy. Neutralize formula-like cells (including leading controls/whitespace variants) with a documented protective apostrophe where appropriate; CSV quoting alone is insufficient [SEC2]. This transformation can change cell values on re-import, and no universal spreadsheet safety or lossless round-trip guarantee is claimed. Keep source bytes privately during retention. Stream the export and return it as an attachment with `nosniff`.

**Lifecycle.** Use simple size limits, a best-effort retained-preview count and expiry plus grace-period cleanup (section 7.5). No storage reservation ledger, lease/metadata lock, session binding or status-lock handshake. Do not regenerate result artifacts on apply. A missing artifact after confirmed commit is a delivery failure, not a rollback.

## 6. Entry point contracts

### CLI (required)

```sh
php bin/sync create-schema
php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
php bin/sync import --file sample/enrolments_sample.csv --format=text
```

The JSON formatter writes exactly `{"rows":[{"line":1,"action":"create","reason":"ok"}]}` with one entry per logical data row, sorted by line. Empty valid input returns `{"rows":[]}`. No extra stdout logs or summary fields in JSON mode. Diagnostics go to stderr. Configure the CLI bootstrap before application work: `display_errors=stderr` (or disabled with error logging to stderr), `error_reporting=E_ALL`, and an error handler converting unsuppressed warnings/notices/deprecations into exceptions at the entry-point boundary. Handle expected I/O failures explicitly; do not suppress them globally. Test bootstrap warnings and fatal parse errors for stdout purity. Complete classification before emitting JSON; for real imports emit success results after commit. Stream compact JSON with fixed key order and checked writes. An interrupted output stream cannot be repaired into valid JSON, so report failure and known commit outcome on stderr when possible.

Exit codes: 0 for completed operations including rejects, 2 for invalid invocation, 1 for other operation or delivery failures (including busy/uncertain commit, with a stable diagnostic code on stderr). Default format is text. `create-schema` is explicit, repeatable, and serialized using the common writer lock. It is never invoked by dry run. A real import on missing schema fails with instructions to run `create-schema`.

### HTTP API (proposed)

| Method and route | Input | Output |
| --- | --- | --- |
| POST `/api/imports/preview` | Multipart CSV `file` | 201: `preview_id`, `apply_token`, expiry, summary |
| GET `/api/imports/{preview_id}/rows` | `action` (optional), `position` (default 0) | 200: bounded detail rows, counts, next position |
| GET `/api/imports/{preview_id}/rejects` | Read capability | 200: streamed `rejects.csv` |
| POST `/api/imports/{preview_id}/apply` | JSON `apply_token`; no client-supplied plan | 200: committed summary/receipt, including confirmed repeats; 409 if stale |
| GET `/api/imports/{preview_id}/status` | Read capability | 200: committed receipt or unconfirmed; 503 if database unavailable |
| GET `/api/health` | None | Readiness status without sensitive data |

Use the same rows/rejects endpoints for retained preview and confirmed result artifacts; the status/receipt distinguishes committed results. An expired unapplied preview cannot be read after its apply TTL; committed artifacts may be read through result retention. Never return an unconfirmed plan as committed. A known expired preview returns 410; an unknown or already purged identifier returns 404. Check receipt for retained committed results after the apply TTL. Requests with an invalid secret receive a generic 404. No cookies or cookie jar are required; document a curl-only flow.

Use a consistent error envelope, e.g. `{"error":{"code":"stale_preview","message":"Generate a new preview before applying."}}`. Proposed statuses: 400 invalid input, 413 configured upload limit exceeded, 404 unknown/invalid capability, 410 known expired preview, 422 unrecoverable CSV, 409 stale preview, 503 database unavailable/lock timeout/temporary capacity exhaustion, 500 unexpected errors. Row-level validation failures are successful preview responses. Do not expose SQL errors or stack traces. Summary includes enrolment action counts plus person change and warning counts. Detailed rows include relevant normalized old/new values and bounded diagnostics. Optional MCP invokes the same services and requires the same-file preview token before apply.

### Shared error handling and recovery

Graceful error handling is mandatory. Recoverable invalid rows are ordinary classification results, not exceptions. Preserve bounded field-specific diagnostics and continue; abort before permanent writes if the CSV structure cannot be trusted. Use one typed operation exception with stable code, safe message, optional row/field and retry guidance; keep adapters responsible for delivery. Apply errors also carry `not_committed`, `committed` or `unknown` outcome when known.

| Failure | Recovery | HTTP status |
| --- | --- | --- |
| Invalid arguments/parameters, missing or unreadable source | Explain the input problem; no import work or writes | 400 (unexpected server I/O: 500) |
| Missing/duplicate required header, unrecoverable quoting | Abort; identify structure and row where known | 422 |
| Recoverable invalid row, duplicate, stale or role conflict | Report affected rows; continue eligible rows under Q5/Q10/Q11/Q12/Q13 | 200/201 with classifications |
| File, record or column cap exceeded | Abort; explain limit without truncation | 413 |
| Unknown/invalid capability, expired or stale preview | Refuse new writes; return matching committed receipt if available; otherwise regenerate when needed | 404/410/409 respectively |
| Lock timeout, transient DB failure or temporary storage capacity | Safe retry if known not committed; revalidate before retry | 503 |
| SQL constraint or unexpected persistence outcome | Roll back complete transaction; do not silently skip planned writes | 500 (409 for recognized state conflict) |
| Disk/write failure | Remove incomplete artifacts; abort before commit or report committed delivery failure afterward | 503 for capacity, otherwise 500 |
| Connection/response lost during or after COMMIT | Do not infer rollback; check receipt or re-preview | Report unknown/committed if response possible |
| Unexpected defect | Safe message and operation ID; restricted diagnostic logging | 500 |

Map recognized PostgreSQL SQLSTATEs at the store boundary (e.g. 55P03 lock timeout, 57014 cancellation/statement timeout, 40P01 deadlock, 08xxx connection errors, 53100 disk full). Interpret connection errors in the context of the commit phase; a transport error during COMMIT is not proof of rollback. Do not expose SQL/bind values or stack traces.

Use a single top-level error boundary per entry point. Attempt rollback before commit if a transaction is active; release connections, files and temporary relations in `finally`, preserving the original error if cleanup fails. Hard termination or OOM may prevent formatted errors or cleanup; expiry handles abandoned artifacts. No automatic write retry. Keep CLI stdout pure; on delivery failure report nonzero and known outcome to stderr where possible. HTTP error fields may include operationId, retryable and commitOutcome. UI must distinguish committed success from unknown outcome and offer an explicit recovery action. Log operation ID, code, phase and bounded technical context, never raw personal values or secrets. Test real adapters and unchanged business state on pre-commit failure.

### React UI

One screen with local state and a typed fetch client: idle, processing, preview ready, applying, completed and error. Provide file selection, action totals, action filters, bounded row pages with before/after values, person warnings, apply confirmation, result counts and rejects download. Disable apply while in flight, but rely on backend token/transaction enforcement for correctness. On failure show an actionable error banner. If outcome is uncertain, offer a manual status check or new preview; do not build automatic polling initially. Keep the apply secret in memory, never in the URL or persistent browser storage. Use a same-origin streamed download link for rejects, avoiding a large JavaScript Blob. Cancel obsolete page fetches and ignore stale responses; cancelling apply is not a rollback guarantee.

## 7. Performance, resource budgets and failure containment

The explicit acceptance requirement is processing a 200,000-row file with PHP `memory_limit=128M`. The design goal is a bounded working set, not a row-count cap. Limits below are proposed configurable starting values, not measured safe capacities or additional Moodle requirements. Do not reject a normal 200,000-row file merely to make the memory test pass.

### 7.1 Lazy pipeline and backpressure

- The CSV reader yields one bounded logical record at a time; normalisation and validation consume and yield one record at a time. Use ordinary `iterable` contracts and `Generator` implementations where useful. A consumer must not use `iterator_to_array`, collect all rows, or hide a full materialisation behind a generator.
- The staging writer consumes the pipeline synchronously. A flush completes before the producer resumes, so slow database writes naturally apply backpressure. Do not introduce an unbounded in-memory queue or asynchronous staging pool.
- Start with at most 500 rows **or** 2 MiB of accumulated staged payload per batch, whichever is reached first. Account for retained normalised values, diagnostics, and parameter payloads, not just CSV bytes. Flush before adding a row that would exceed the budget; release the previous batch and statement parameters after each flush. The batch limit must accommodate an individually accepted record or explicitly handle it in a bounded single-record transfer.
- Treat approximately 64 MiB of PHP-managed memory as a soft warning/early-flush threshold, leaving room for parsing, driver buffers and serialization. It is not an allocation guard or a hard process RSS limit. The required 128M hard limit remains enabled. Track actual peak PHP memory and process RSS separately.
- Start with prepared bounded multi-row inserts. Only adopt a genuinely streaming PostgreSQL COPY implementation if measurement establishes a staging bottleneck and the driver API can be used without accumulating all input. Direct COPY of unvalidated input into permanent tables is not allowed.

### 7.2 Guard individual records and output allocations

**CSV reader.** A generator cannot prevent an oversized allocation before `yield`. Implement one small, independently tested streaming tokenizer/decoder, reading fixed 64 KiB chunks and tracking field-start, unquoted, quoted and after-quote states. Decode fields directly, including doubled quotes; do not maintain two independent parsers. Support LF, CRLF and CR record separators, quoted multiline fields, a UTF-8 BOM only at file start, and trailing empty fields. Check the record byte budget and 256-column cap before growing field buffers/arrays. Use bounded chunk slices; optimize scanning with `strcspn`/`strpos` only if benchmarks identify a bottleneck. No backslash escape semantics. Treat ambiguous malformed quoting, EOF inside quotes, record/column cap violation and structural header failures as fatal before permanent writes. A well-framed row with a mismatched field count is a recoverable structural row error. Header names match required names exactly after BOM handling; extra columns are ignored for import but preserved for rejects. Missing or duplicate required headers are fatal. A zero-byte file fails; header-only input is a no-op.

Ignore completely blank trailing logical records (no characters between record separators); interior blank records count as invalid data rows. Preserve line numbering by keeping only a pending blank count and its starting logical number, emitting pending rows when the next nonblank record appears, or discarding them at EOF. Quoted empty fields, comma-only and whitespace-only records are not completely blank. This is an explicit interpretation, not a specified Moodle rule. Use the same reader on rejects reconstruction.

**Input safeguards.** Start with 128 MiB file limit and 1 MiB logical-record limit. Enforce file size during reading as well as before opening when known. Support UTF-8 only; reject UTF-16/UTF-32 BOM with a clear file-level error. Invalid UTF-8 or embedded NUL in otherwise recoverably framed records is a row-level rejection with precise diagnostics and the `missing_field` compatibility code; invalid header encoding is fatal. Never bind invalid text to PostgreSQL. Check field lengths before and after normalisation, never truncate identifiers. Proposed byte bounds: email 254, course code 256, first/last names 1 KiB each, role/status/timestamp inputs 128 each. Use ASCII email validation with PHP `FILTER_VALIDATE_EMAIL` (no Unicode-email flag), trim and lowercase per Q9; do not claim this validates deliverability or all RFC-valid/internationalized addresses. Names use NFC and Unicode-aware whitespace normalization, preserving case and punctuation. Limits and encoding policy are safety/compatibility assumptions, not domain requirements. Apply the Q12 primary precedence for reliably mappable records, with structural/encoding failures mapped to `missing_field` where no precise CLI code exists. Retain bounded independent diagnostic codes and field names, not raw invalid text.

**Timestamp grammar.** Accept exactly `YYYY-MM-DDTHH:MM` with optional `:SS` and optional 1–6 fractional digits following seconds. No timezone suffix, offset, date-only value, space separator, leap second or `24:00`. Use strict calendar/time validation and a fixed `Pacific/Auckland` timezone. Reject local years outside 0001–9999 and reject UTC conversion outside that same range; normalize to UTC with microsecond precision. Check `DateTimeImmutable::getLastErrors()` for either `false` or error/warning counts. Validate DST gaps and folds using timezone transitions, not round-trip formatting alone. For historical offsets, use actual timezone rules; do not assume all offsets are whole hours. Any invalid or unrepresentable date maps to `bad_date`, not a SQL error. Optional bounded transition cache only if profiling warrants it. Validate the grammar, boundary years, fractions, gaps/folds and leap days in the actual PHP 8.4/PG16 environment.

**Output bounds.** PHP 8.4 PDO PostgreSQL must not rely on lazy single-row fetching introduced in PHP 8.5 [PHP2]. Use keyset queries over materialised results (e.g. `WHERE line > :last ORDER BY line LIMIT :n`); use bytewise ordering for textual fingerprint keys. Close each statement before the next query. No unbounded SELECT wrapped in a generator, `fetchAll` on complete datasets, or large `RETURNING` result sets. Start with 500 compact CLI rows per fetch and smaller batches for wide detail/person results (e.g. 32, with maximum selected field sizes accounted for). Bound every query result before fetching based on maximum row width; driver buffers may not count toward PHP memory_limit. An explicit SQL cursor with bounded FETCH is an alternative [PG4], not another implementation requirement. Keep per-row diagnostics bounded and business fields constrained; a proposed 64 KiB maximum encoded detail row leaves ample room for valid bounded fields, and must be verified with escaping and before/after values. Never silently truncate reviewed values. Reject export uses a second bounded source scan and compact ordered rejects, not wide raw-record queries. Stream JSON and CSV, check short writes and close/rename results, and hash incrementally. The preview response uses the row/byte limits in section 5. Do not rely on post-fetch memory checks as an allocation guard.

### 7.3 PostgreSQL query and resource budget

Use set-based grouping and joins with indexed permanent identities and useful staging indexes. Analyze staging tables after loading; verify query plans for both uniform data and extreme duplicate/person skew. Inspect expensive read/classification statements with `EXPLAIN (ANALYZE, BUFFERS)` on the test database. Avoid quadratic joins and per-row lookups. Do not raise database memory settings globally to mask slow queries.

Use conservative PostgreSQL settings and measure memory and temporary disk consumption under simultaneous imports. Start with per-operation `work_mem=4MB`, `temp_buffers=8MB` before creating temp tables, `temp_file_limit=512MB` where the deployment role can configure it, and `max_parallel_workers_per_gather=0` for import sessions initially. These are trial budgets, not hard aggregate memory bounds. Treat 60s statement timeout as provisional and tune from the slowest measured valid workloads with margin. Avoid running the application as a superuser merely to set a privileged parameter; configure it at database/role setup when needed. Keep PostgreSQL autovacuum enabled for permanent tables. `work_mem` is a budget per applicable plan operation, not a per-connection or total memory cap; hash operations can use a multiplier. Configure finite statement/lock/idle transaction timeouts (initially 60s/10s/120s respectively), plus a finite connection timeout and a monotonic 300s application operation deadline checked between bounded stages. Align the HTTP proxy and server deadline with a measured processing budget and margin. PG16 statement timeout applies per statement, not to the whole import [PG5]; PHP execution-time configuration alone is not a reliable wall-clock limit for external I/O. Never cancel a COMMIT by claiming rollback. Implementation note (Task 04): with `pdo_pgsql` the DSN `connect_timeout` parameter is not enforced when a server accepts a connection and then stalls (measured: the attempt ran until the server closed it); the connect timeout is therefore applied through `PDO::ATTR_TIMEOUT`, which bounds connection establishment only, not a statement or an established connection. Revisit budgets based on measured runtime, not by disabling protection. `temp_file_limit` does not limit explicit temporary tables or permanent WAL/data growth. Keep DB/container capacity and disk headroom sufficient for the measured workload. Treat disk or query-budget failures as explicit operation failures, not as permission to commit a partial import.

### 7.4 Admission control and HTTP availability

Use a bounded multi-worker HTTP server for the Linux Compose demo, initially two PHP worker processes serving requests (verify actual concurrency of the configured server; PHP's experimental built-in worker setting may count workers differently from the parent). PHP-FPM with a bounded pool and small HTTP front end is an alternative only if the demo server cannot meet measured requirements. Keep synchronous requests. This bounds HTTP processing concurrency; it does not bound independent CLI processes. Document a supported aggregate stress envelope of two simultaneous expensive operations initially (HTTP or CLI); operators should not run unlimited parallel CLI imports. The database apply lock still protects cooperating writers beyond that envelope, but resource availability is not guaranteed. Defer shared admission slots unless measured workload requires them. An extra HTTP request may wait in the server's queue rather than receive an immediate 503. Use finite network/proxy timeouts and measure availability under load; two busy workers can block reads/health temporarily.

Set `upload_max_filesize` to the accepted file limit, `post_max_size` above it for multipart overhead, `max_file_uploads=1`, and use a private upload spool. Recognize PHP upload error codes and detect oversized POST bodies even when `$_FILES` is empty; configure the actual HTTP/proxy body limit including chunked requests where supported. Return 413 for oversized input. Enforce application limits while streaming; do not rely solely on Content-Length. Configure upload/request deadlines from measured durations and margin, and keep database connection/lock/statement timeouts finite. No PHP sessions, so there is no session-lock serialization. Cancellation/disconnection does not prove rollback. A worker pool is a simple demo safeguard, not production admission control or a hard wall-clock guarantee.

### 7.5 Disk and lifecycle budget

Keep uploads, manifests, indexes and result files in a private named volume separate from the source bind mount. Start with per-preview artifact limit 512 MiB (including original, partial files, indexes and rejects) and a configurable retained-preview count (e.g. 10). These are provisional; adjust to measured normal 200k-row workloads. Enforce the actual encoded-byte budget during writes, check file sizes and available disk headroom, and fail cleanly if the budget or I/O fails. Count incomplete directories as retained for capacity checks. The count/free-space check is best effort: concurrent workers may race and modestly exceed it. No reservation ledger or filesystem bookkeeping locks. A real filesystem quota, if available, is the hard storage boundary; free-space checks alone do not guarantee capacity. Measure DB temp/WAL and permanent storage separately.

Use a simple bounded cleanup pass before HTTP preview creation, or a repeatable maintenance command. Expired unapplied previews are unreadable/unapplicable at the apply TTL, but their private directories are eligible for deletion only after the additional 24-hour grace period. Retain committed artifacts and receipts through the same result-retention deadline. Remove old incomplete directories using creation time and a conservative grace period well beyond normal operation duration. Never delete fresh previews merely to make room; reject new previews when count/budget is exhausted. Receipt cleanup uses a short transaction and the common advisory lock, outside dry runs. An expired token can never initiate a new write even if its receipt was purged. No per-preview lease or metadata lock: the grace period is deliberately much longer than the expected operation duration. A stalled operation beyond the grace window, missing files or cleanup race must fail gracefully; confirmed committed data remains safe. An operation exceeding its checked deadline cannot be promised immediate cancellation of blocked I/O. Check expiry again before apply under the writer lock; receipt is authoritative after commit. Clean incomplete artifacts on ordinary exceptions, with expiry as fallback after hard termination. No HA or guaranteed recovery after host/disk loss is claimed.

### 7.6 Measurement and risk acceptance

Record environment (CPU, RAM, disk, PHP/PG versions and config), fixture seed and counts, parse/validate, stage, classify, diff/fingerprint, lock wait/hold, persistence, commit and output durations. Capture `memory_get_peak_usage(true)`, maximum RSS, database/container resource usage, spill and artifact bytes. Keep metrics on stderr/logs. Run 10k, 50k and 200k rows with `memory_limit=128M`: PHP memory should plateau; target at most 80 MiB PHP-managed peak for representative inputs, subject to evidence. Include valid, all-invalid, duplicate-heavy, role conflict, one-person-many-course, existing-data and wide-record fixtures; test preview/apply/replay and concurrent independent processes. Inspect costly SQL plans and tune provisional budgets from measured durations. Do not change required fixtures to hide budget failures. The detailed test matrix is in section 9.

| Risk | Controls | Residual target (unverified) |
| --- | --- | --- |
| PHP allocations | Lazy pipeline, bounded parsing/transfers/results | Low |
| DB CPU/memory/disk and HTTP availability | Set-based SQL, measured budgets, bounded workers | Low–medium |
| Concurrent corruption or partial writes | Common lock, fresh diff, atomic transaction/receipt | Low |
| Artifact exhaustion or loss | Size/count limits, grace cleanup, recoverable receipt | Low–medium |
| Stale or repeated apply | Value-based fingerprint, receipt | Low |
| UI memory | Bounded paginated responses | Low |

These are targets, not measured guarantees. No arbitrary latency SLA is imposed by the brief. Avoid extra mechanisms merely to claim a lower risk score.

## 8. Docker, configuration and security

Extend the starter Compose services (`db`, `api`, `web`) rather than replacing them. PostgreSQL 16 retains its named data volume. Build the PHP 8.4 image with `pdo_pgsql`, `intl`, `mbstring`, Composer dependencies and explicit php.ini settings (memory, uploads, logging). Verify required extensions in the actual image. Keep Composer dependencies visible when source is bind-mounted (e.g. named vendor volume or install into the mounted project); do not accidentally hide built dependencies. The starter Node 22 image runs Vite with a lockfile and reproducible installs. Configure Vite proxying `/api` to the API service and publish both web and API ports on `127.0.0.1` for independent curl testing. Restrict DB port to loopback if published, or leave it internal. Document base URLs. Use the bounded HTTP server in section 7.4; the built-in development server is not production-ready.

Provide a readiness-aware explicit schema initialization step for Compose `up` before API serving. Do not make every container entrypoint or dry-run invocation create permanent schema objects. A direct CLI dry run against a fresh DB must tolerate missing schema (section 5). `create-schema` uses a transaction and common advisory lock, is repeatable, and detects incompatible partial schemas rather than silently claiming success. Create an isolated test database by explicit setup, never drop/truncate a configured non-test DB. Test fresh setup, repeated/concurrent create-schema and direct API health.

Read DB host, port, name, user, password, private storage path, worker settings, deadlines, input/batch/output/storage limits and TTL from configuration. Supply `.env.example` with local-only defaults, no actual secrets or uploaded files. Use a named private volume with restrictive permissions (directory 0700/file 0600 where supported). Ignore client filenames; use random paths outside the document root [SEC1]. Parameterize SQL and validate routes/filter/positions. Same-origin web requests, Origin checks for browser mutations (permit no-Origin scripted calls), no permissive CORS, no cookies, and separate random read/apply capabilities. Do not log apply secrets, read capabilities, request bodies, raw personal data or SQL parameters. Configure request logging where possible; the demo server may log paths, so treat its logs as sensitive, restrict access and document this residual read-capability exposure. Send no-store responses for sensitive data and a restrictive referrer policy. React escapes untrusted text; no raw HTML. Authentication/RBAC, TLS and multi-tenant isolation are outside the local challenge scope.

Use PSR-12, `declare(strict_types=1);` and TypeScript strict mode. Preserve starter conventions. Log operation ID, phase, durations and counts, not raw data or secrets. Configure CLI diagnostics explicitly to stderr and verify the JSON contract even under injected warnings. Avoid running the application as a database superuser just to set privileged resource parameters.

## 9. Testing and acceptance criteria

Write critical behaviour tests before asking the implementation agent to complete each component. Tests must exercise the same import services used by real entry points.

| Test level | Key behaviours |
| --- | --- |
| Unit | Name/email normalisation; missing fields; invalid enums; date format/range; Auckland gap/fold; deterministic precedence; CSV headers, quoting and logical row numbering |
| Integration: classifier | Valid/invalid overlap; all rows in role conflict; first valid duplicate wins; older duplicate; interleaved duplicates; exact source row order |
| Integration: persistence | Create; role/status/date update; older skip; equal different skip; timestamp-only update; repeated file no state/sequence changes; header-only no-op; missing enrolment retained; person-level precedence and tie warnings |
| Integration: transaction | Two independent connections/processes contend for the same advisory lock; waiter reads committed data; stale fingerprint rejected; same token concurrently applied once; rollback on failure; dry run leaves permanent rows/schema/sequences unchanged |
| Contract | CLI argument handling, stdout exact JSON shape, stderr diagnostics, HTTP preview/apply/reject download, invalid and expired token errors, curl-only flow without cookies, fresh DB without schema, injected PHP warnings; missing/unreadable files, malformed headers, invalid arguments, safe error envelopes and exit statuses |
| Performance | 10k/50k/200k scaling; 200,000 rows under 128M for dry run, preview and apply; exact result count; skew, invalid and wide-row workloads; bounded input/output; SQL plans and RSS; replay idempotency; real proxy upload and worker concurrency |
| Stress and failure recovery | Two concurrent same/disjoint-key imports; worker overload; lock and statement timeouts; disk budget/short write; malformed tail; failure after person writes and before COMMIT; disconnect during/after COMMIT; concurrent token reuse; missing artifacts and TTL cleanup. Verify no partial writes, released resources, receipt recovery and no automatic mutation replay. |
| UI smoke | Upload sample, filter rows, inspect changes, apply, view result and download rejects; verify stale-preview recovery, actionable file errors, rejected-row feedback and uncertain apply outcome recovery |

The starter sample contains 36 logical data rows. Expected empty-database dry-run result: 32 creates, row 5 `skip/invalid_email`, row 10 `skip/missing_field`, rows 15 and 16 `conflict/role_conflict_in_file`. The independent review confirmed these on its throwaway environment; the actual PHP 8.4/PostgreSQL 16 application has not been tested. Add separate fixtures for scenarios the sample does not exercise. Concurrency tests must use independent connections/processes; a single-threaded development HTTP server is not a concurrency test.

## 10. Implementation order

| Stage | Deliverable / verification gate |
| --- | --- |
| 1 | Composer, PHP 8.4 image/extensions, php.ini and CLI error bootstrap, PostgreSQL 16 schema, isolated test DB and Compose ports. Verify clean startup, repeated/concurrent schema creation, and stdout purity. |
| 2 | Bounded CSV tokenizer, row model, normalization, validation and timestamp grammar. Test chunk boundaries, blank rows, malformed tail, byte/column caps, encoding, date bounds and exact precedence. |
| 3 | Temporary staging, within-file classification, CLI dry run and bounded retrieval. Match exact sample JSON; fresh DB without schema and empty schema yield identical output; prove no persistent writes. Run 200k valid/duplicate/invalid dry runs. |
| 4 | Person resolution, stored-record diff, guarded writes, timeouts and common advisory lock. Verify replay, stale protection, timestamp-only changes, rollback and independent concurrent processes. |
| 5 | Private preview storage, one row file and offset indexes, reject reconstruction, fingerprints, split read/apply capabilities, commit receipt, simple TTL cleanup and HTTP endpoints. Verify curl-only access, expired/invalid/stale tokens, concurrent reuse, missing artifacts and uncertain commit recovery. |
| 6 | Minimal React UI, bounded worker/upload configuration, error states and streamed rejects download. Exercise clean Docker startup, real proxy and API reachability. |
| 7 | Volume/skew/concurrency benchmarks and failure injection on required versions. Tune budgets from evidence, fix measured bottlenecks, update README, root DECISIONS.md and honest AI_USAGE.md. |
| 8 (optional) | MCP adapter only after mandatory requirements pass. |

Keep the core and exact CLI contract ahead of optional UI polish. Write critical behaviour tests before each implementation stage where practical; review actual diffs and run relevant tests before small imperative commits. Do not fabricate tests, results or AI review history. A bug fix should include a regression test. Do not implement deferred mechanisms speculatively.

## 11. Review points and known limitations

- Q1–Q4 retain absent enrolments. The brief literally says the database must match the file, but it also requires stale protection and has no deletion action. Our non-destructive record-level interpretation may not satisfy a complete-snapshot reading. Keep it unless Moodle clarifies otherwise; do not build speculative snapshot modes. A set-based missing-key comparison could be added if required later.
- Restricted CLI reason codes cannot fully express every failure. Retain Q12/Q13 precedence and compatibility mappings; the order in which the brief lists reasons is not explicit precedence. Ask Moodle if practical about snapshot scope, unsupported role/status reasons and multi-error precedence; no clarification is assumed.
- Temporary staging adopts a no-persistent-change interpretation of dry run; it is not literally no database operations. Person freshness assumes the row timestamp versions personal information. Keep deterministic name tie rules and meaningful warnings.
- A global advisory lock trades throughput for correctness among cooperating writers only. Before/after fingerprint values detect changes present at recomputation, not external SQL races after recomputation. Bounded HTTP workers do not restrict independent CLI processes. Retained-preview count/free-space checks are best effort, not hard quotas. TTL plus grace cleanup does not pin indefinitely stalled readers. Single-host synchronous HTTP can queue or time out; no HA, production auth or strict aggregate service SLA is claimed.
- Read IDs are sensitive capabilities; default development server logs may expose paths to operators. Restrict local network and log access. A receipt resolves ambiguous token-based commits only within retention; absent receipt means unconfirmed, not rollback. Direct CLI can be safely re-previewed under the current stale policy but cannot recover the original result receipt.
- New assumptions to mirror in root DECISIONS.md: timestamp grammar and year range, UTF-8/invalid-byte handling, email validity and size limits, trailing blank records, rejects scope/formula transformations, missing-schema dry run, CLI exit/default format and receipt/expiry behavior. This architecture revision does not itself edit DECISIONS.md or claim author approval from Moodle.
- Required PHP 8.4/PostgreSQL 16 behavior, 200k memory/RSS, SQL runtime, HTTP worker behavior, storage bounds and failure tests remain unverified. The independent reviewer used PHP 8.3/PostgreSQL 17 for exploratory tests. No implementation or benchmark is claimed. Resource values are provisional.

### Independent review disposition (round 2)

| Finding | Resolution |
| --- | --- |
| A-01 | Simplify: bounded HTTP workers and documented CLI envelope; remove leases, reservations and shared admission locks. |
| A-02 | Split read capability and apply secret; no session dependency; document residual read-ID exposure. |
| A-03 | Dry-run tolerance for completely absent schema; explicit setup for real writes. |
| A-04 | Explicit stderr/error bootstrap and stdout contract tests. |
| A-05 | Retain Q1–Q4, acknowledge literal requirement risk and seek clarification if practical. |
| A-06 | Strict timestamp grammar, microsecond precision and local/UTC year bounds. |
| A-07 | Retain centralized Q12/Q13 assumptions; clarify if practical. |
| A-08 | Receipt-only status: committed or unconfirmed; remove reconciliation locks. |
| A-09 | Remove diagnostic prose, keep normalized before/after values and stable codes; bytewise ordering. |
| A-10 | One bounded tokenizer/decoder, trailing blank policy, optimize only after profiling. |
| A-11 | Reconstruct rejects from retained input; single detailed row file with small indexes. |
| A-12 | Serialize after read-only transaction from materialised temp tables. |
| A-13 | Publish API and web on loopback, document direct curl flow. |
| A-14 | Provisional timeouts; tune from measured workloads. |
| A-15 | Align matrix and root deliverable layout; record additional assumptions in decisions. |
| A-16 | Minimal UI and manual receipt/status recovery. |

The additional file-index design is a proposed implementation choice for one-copy previews, not a direct reviewer recommendation. Benchmark it and keep the implementation straightforward. Tier-2 enhancements (shared admission, more elaborate storage controls, polling, scanner tuning) remain deferred unless measured necessity warrants them.

## 12. Research references and design verification

The references below are retained from the earlier research-reviewed architecture and support the proposed mechanisms. The independent round-2 review was incorporated into this revision; its experiments used different versions from the required environment. These references and review findings do not establish that the implementation works.

| Reference | Source | Design implication |
| --- | --- | --- |
| PHP1 | [PHP fgetcsv](https://www.php.net/manual/en/function.fgetcsv.php) | Explicit escape argument in 8.4 if using PHP CSV functions for export; native CSV reader alone does not provide the needed record-boundary guarantees. |
| PHP2 | [PDO PostgreSQL class](https://www.php.net/manual/en/class.pdo-pgsql.php) | Do not rely on the PHP 8.5 lazy single-row feature in PHP 8.4; bound SQL result size. |
| PHP3 | [PHP memory_get_usage](https://www.php.net/manual/en/function.memory-get-usage.php) | PHP allocation metrics do not represent total process RSS. |
| PHP5 | [PHP built-in server](https://www.php.net/manual/en/features.commandline.webserver.php), [FPM configuration](https://www.php.net/manual/en/install.fpm.configuration.php) | Bounded local workers; demo server not production. |
| PHP6 | [PHP core configuration](https://www.php.net/manual/en/ini.core.php) | Align upload/post/memory budgets; measure actual allocations. |
| PG1 | [PostgreSQL 16 transaction isolation](https://www.postgresql.org/docs/16/transaction-iso.html), [explicit locking](https://www.postgresql.org/docs/16/explicit-locking.html) | Acquire exclusive transaction lock before current-state reads in READ COMMITTED. |
| PG2 | [PostgreSQL 16 SET TRANSACTION](https://www.postgresql.org/docs/16/sql-set-transaction.html) | Read-only preview transaction permits DML on existing temp tables, not DDL/TRUNCATE. |
| PG3 | [PostgreSQL 16 routine vacuuming](https://www.postgresql.org/docs/16/routine-vacuuming.html), [EXPLAIN](https://www.postgresql.org/docs/16/sql-explain.html) | Analyze temporary staging; measure plans and spill. |
| PG4 | [PostgreSQL 16 FETCH](https://www.postgresql.org/docs/16/sql-fetch.html) | Explicit bounded fetch is an alternative to keyset pagination. |
| PG5 | [PostgreSQL 16 resource consumption](https://www.postgresql.org/docs/16/runtime-config-resource.html), [client defaults](https://www.postgresql.org/docs/16/runtime-config-client.html) | Work memory per plan operation; temporary-file limit excludes explicit temp tables; finite per-statement/lock/idle timeouts. |
| SEC1 | [OWASP File Upload Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html) | Private file storage, restricted input and resource limits. |
| SEC2 | [OWASP CSV Injection](https://owasp.org/www-community/attacks/CSV_Injection) | Spreadsheet formula safety is distinct from CSV quoting. |

**Final decision:** Keep the generator-based layered monolith, bounded CSV decoder and transfers, set-based PostgreSQL staging, read-only dry runs, exclusive transactional apply, simple file-backed previews, commit receipts and synchronous bounded HTTP workers. Remove the speculative coordination mechanisms. Retain the documented business rules, three specification ambiguities and explicit assumptions; verify the mandatory requirements on PHP 8.4 and PostgreSQL 16 before claiming success.