# Task 03 — CLI verification scenarios

Executed on 2026-12-16 inside the project's `api` container (PHP 8.4.28, `memory_limit=128M`) against branch `feat/03-cli-initialization`. The original run was followed by a second run after the review corrections described below; all results in this document are from the second run. Task 04 converted these scenarios into automated regression tests, keeping the scenario ids in the test data names: `tests/Unit/Cli/` (`ImportOptions`, `Output`, `Application`, placeholder commands), `tests/Contract/CliContractTest.php` (R, H, U, V, K) and `tests/Contract/CliRobustnessContractTest.php` (E, B, F and the injected faults). Not converted: the blocking-write limitation (section 4b), because a test would hang, and the slow-reader timing as a wall-clock measurement (the automated test uses a generous retry budget instead).

Exit codes: 0 completed (including rejected rows), 2 invalid invocation, 1 any other failure. A valid invocation with a missing, inaccessible or malformed input file is exit 1, not 2; file access is not checked yet (the intake tasks own it), so `import --file /nonexistent/missing.csv` currently reports `not_implemented` (case R9).

## Review findings and corrections

The Task 03 review (PR #2) raised three findings:

1. **Option-like separated values.** `import --file -x` was accepted as a filename because only values beginning with `--` were rejected. Now any separated value beginning with `-` is treated as a missing value, including a lone `-` (standard input is not supported). A path beginning with a hyphen is supplied as `--file=-x.csv` or `--file ./-x.csv` (cases V1–V6).
2. **Echoed unrecognised tokens.** Sanitising unknown command and option names does not guarantee a secret is removed. Unknown-command and unknown-option messages are now the generic `Unknown command.` and `Unknown option.`; known option names may still appear in validation messages (cases K1–K9 and U12–U26). The earlier `SECRETCMD=abc` fix is superseded by this change.
3. **Blocking writes.** `Output` bounds consecutive zero-progress writes, not the duration of one blocking `fwrite()`. The slow-reader and stuck-reader checks in section 4 use non-blocking streams only; section 4b shows that a blocking stream with a stalled reader is not bounded. This is documented in the `Output` class comment and deliberately not fixed now; revisit when streamed import results are implemented.

## How to run

The harness files are listed in the appendix. Save them in a directory (here `$SCRATCH`) and run:

```powershell
docker compose run --rm --no-deps -v "${SCRATCH}:/scratch:ro" api sh /scratch/cases.sh
docker compose run --rm --no-deps -v "${SCRATCH}:/scratch:ro" api php /scratch/parser.php
docker compose run --rm --no-deps -v "${SCRATCH}:/scratch:ro" api sh /scratch/faultloop.sh
docker compose run --rm --no-deps -v "${SCRATCH}:/scratch:ro" api php /scratch/output.php
docker compose run --rm --no-deps -v "${SCRATCH}:/scratch:ro" api sh -c "timeout 6 php /scratch/blocking.php; echo exit=$?"
```

## 1. Command-line scenarios (`cases.sh`)

Expected: `R*` exit 1 with stdout empty and `not_implemented` on stderr; `H*` exit 0 with usage on stdout and empty stderr; `U*` exit 2 with stdout empty and a `usage_error` on stderr; `V1`, `V2`, `V5` exit 2 and `V3`, `V4`, `V6` exit 1 `not_implemented`; `K*` exit 2 with `secret echoed` = none; `E*` and `B*` as described below. All rows matched these expectations.

| id | arguments | exit | stdout bytes | stderr (first line) |
|---|---|---|---|---|
| R1 | `create-schema` | 1 | 0 | sync: error [not_implemented]: The 'create-schema' command is not implemented yet. |
| R2 | `import --file sample/enrolments_sample.csv` | 1 | 0 | sync: error [not_implemented]: The 'import' command is not implemented yet. |
| R3 | `import --file sample/enrolments_sample.csv --dry-run` | 1 | 0 | sync: error [not_implemented]: The 'import' command is not implemented yet. |
| R4 | `import --file sample/enrolments_sample.csv --format=json` | 1 | 0 | sync: error [not_implemented]: The 'import' command is not implemented yet. |
| R5 | `import --file sample/enrolments_sample.csv --format=text` | 1 | 0 | sync: error [not_implemented]: The 'import' command is not implemented yet. |
| R6 | `import --file sample/enrolments_sample.csv --format json` | 1 | 0 | sync: error [not_implemented]: The 'import' command is not implemented yet. |
| R7 | `import --file=sample/enrolments_sample.csv` | 1 | 0 | sync: error [not_implemented]: The 'import' command is not implemented yet. |
| R8 | `import --dry-run --format=json --file sample/enrolments_sample.csv` | 1 | 0 | sync: error [not_implemented]: The 'import' command is not implemented yet. |
| R9 | `import --file /nonexistent/missing.csv` | 1 | 0 | sync: error [not_implemented]: The 'import' command is not implemented yet. |
| H1 | `--help` | 0 | 384 |  |
| H2 | `-h` | 0 | 384 |  |
| U01 | `` | 2 | 0 | sync: error [usage_error]: Missing command. |
| U02 | `frobnicate` | 2 | 0 | sync: error [usage_error]: Unknown command. |
| U03 | `import` | 2 | 0 | sync: error [usage_error]: Option --file is required. |
| U04 | `import --dry-run` | 2 | 0 | sync: error [usage_error]: Option --file is required. |
| U05 | `import --file` | 2 | 0 | sync: error [usage_error]: Option --file requires a value. |
| U06 | `import --file --format=json` | 2 | 0 | sync: error [usage_error]: Option --file requires a value. |
| U07 | `import --file=` | 2 | 0 | sync: error [usage_error]: Option --file requires a value. |
| U08 | `import --file sample/enrolments_sample.csv --format=xml` | 2 | 0 | sync: error [usage_error]: Unsupported format. Use one of: json, text. |
| U09 | `import --file sample/enrolments_sample.csv --format=JSON` | 2 | 0 | sync: error [usage_error]: Unsupported format. Use one of: json, text. |
| U10 | `import --file sample/enrolments_sample.csv --format` | 2 | 0 | sync: error [usage_error]: Option --format requires a value. |
| U11 | `import --file sample/enrolments_sample.csv --format=` | 2 | 0 | sync: error [usage_error]: Option --format requires a value. |
| U12 | `import --file sample/enrolments_sample.csv --verbose` | 2 | 0 | sync: error [usage_error]: Unknown option. |
| U13 | `import --file sample/enrolments_sample.csv -x` | 2 | 0 | sync: error [usage_error]: Unknown option. |
| U14 | `import --file sample/enrolments_sample.csv --dry-run=1` | 2 | 0 | sync: error [usage_error]: Option --dry-run does not take a value. |
| U15 | `import --file sample/enrolments_sample.csv --file sample/enrolments_sample.csv` | 2 | 0 | sync: error [usage_error]: Option --file was given more than once. |
| U16 | `import --file sample/enrolments_sample.csv --dry-run --dry-run` | 2 | 0 | sync: error [usage_error]: Option --dry-run was given more than once. |
| U17 | `import --file sample/enrolments_sample.csv --format=json --format=text` | 2 | 0 | sync: error [usage_error]: Option --format was given more than once. |
| U18 | `import --file sample/enrolments_sample.csv --format=json --format=json` | 2 | 0 | sync: error [usage_error]: Option --format was given more than once. |
| U19 | `import --file sample/enrolments_sample.csv extra` | 2 | 0 | sync: error [usage_error]: Unexpected argument. |
| U20 | `import --file sample/enrolments_sample.csv --` | 2 | 0 | sync: error [usage_error]: Unknown option. |
| U21 | `create-schema --file sample/enrolments_sample.csv` | 2 | 0 | sync: error [usage_error]: Unknown option. |
| U22 | `create-schema extra` | 2 | 0 | sync: error [usage_error]: Unexpected argument. |
| U23 | `--help extra` | 2 | 0 | sync: error [usage_error]: Help does not accept additional arguments. |
| U24 | `import --help` | 2 | 0 | sync: error [usage_error]: Unknown option. |
| U25 | `import --file sample/enrolments_sample.csv --token=SECRETVALUE123` | 2 | 0 | sync: error [usage_error]: Unknown option. |
| U26 | `SECRETCMD=abc` | 2 | 0 | sync: error [usage_error]: Unknown command. |
| V1 | `import --file -x` | 2 | 0 | sync: error [usage_error]: Option --file requires a value. |
| V2 | `import --file -` | 2 | 0 | sync: error [usage_error]: Option --file requires a value. |
| V3 | `import --file=-x.csv` | 1 | 0 | sync: error [not_implemented]: The 'import' command is not implemented yet. |
| V4 | `import --file ./-x.csv` | 1 | 0 | sync: error [not_implemented]: The 'import' command is not implemented yet. |
| V5 | `import --file sample/enrolments_sample.csv --format -x` | 2 | 0 | sync: error [usage_error]: Option --format requires a value. |
| V6 | `import --file=-` | 1 | 0 | sync: error [not_implemented]: The 'import' command is not implemented yet. |

| id | arguments | exit | stdout bytes | stderr (first line) | secret echoed |
|---|---|---|---|---|---|
| K1 | `SECRETCMD` | 2 | 0 | sync: error [usage_error]: Unknown command. | none |
| K2 | `SECRETCMD=abc123` | 2 | 0 | sync: error [usage_error]: Unknown command. | none |
| K3 | `import --file sample/enrolments_sample.csv --secret-token` | 2 | 0 | sync: error [usage_error]: Unknown option. | none |
| K4 | `import --file sample/enrolments_sample.csv --secret-token=abc123` | 2 | 0 | sync: error [usage_error]: Unknown option. | none |
| K5 | `import --file sample/enrolments_sample.csv -sSECRETVAL` | 2 | 0 | sync: error [usage_error]: Unknown option. | none |
| K6 | `import --file sample/enrolments_sample.csv SECRETARG` | 2 | 0 | sync: error [usage_error]: Unexpected argument. | none |
| K7 | `create-schema --secret-token=abc123` | 2 | 0 | sync: error [usage_error]: Unknown option. | none |
| K8 | `create-schema SECRETARG` | 2 | 0 | sync: error [usage_error]: Unexpected argument. | none |
| K9 | `import --file sample/enrolments_sample.csv --password=hunter2` | 2 | 0 | sync: error [usage_error]: Unknown option. | none |

| E1 | `--help` with stdout to /dev/full | 1 | n/a | sync: error [output_failed]: Output could not be written completely. |
| E2 | `` (no command) with stderr closed | 2 | 0 | (stderr closed) |
| E3 | `import --file x` with stderr closed | 1 | 0 | (stderr closed) |
| E4 | `--help` with stdout closed | 1 | n/a | sync: error [output_failed]: Output could not be written completely. |
| B1 | missing vendor/autoload.php | 1 | 0 | sync: error [bootstrap_failed]: Dependencies are not installed. Run 'composer install'. |
| B2 | autoloader throws during bootstrap | 1 | 0 | sync: error [bootstrap_failed]: The CLI could not start. exception=RuntimeException |
B2 leak check (secret/path in stderr): none
| F1 | parse error via auto_prepend_file | 255 | 0 | PHP Parse error:  syntax error, unexpected token ";" in /tmp/fatal.php on line 2 |
| F2 | warning via auto_prepend_file | 0 | stdout starts: Usage: | PHP Warning:  Undefined variable $undefinedBeforeHandler in /tmp/warn.php on lin |

Notes on specific rows:
- `U25`, `U26`, `K1`–`K9`: secret-looking tokens (`SECRETCMD`, `--secret-token=abc123`, `-sSECRETVAL`, `--password=hunter2`, positional `SECRETARG`) never appear in stderr, with or without `=`, for `import` and `create-schema`.
- `V1`, `V2`, `V5`: a separated value beginning with `-` is rejected. `V3`, `V4`, `V6`: the `=` form and a `./` path are accepted (they reach the placeholder). `--file=-` is accepted as the literal file name `-`.
- `E1`/`E4`: a failed or closed stdout is exit 1 with `output_failed` on stderr. Output already written before the failure cannot be recalled.
- `E2`/`E3`: with stderr closed the exit codes are unchanged (2 and 1) and nothing fails recursively.
- `B1`/`B2`: failures before the application exists exit 1 with `bootstrap_failed`, empty stdout, and no exception message, path or secret.
- `F1`: a PHP parse error (a fatal) goes to stderr with stdout empty, but PHP's own exit code is 255, not 1. It cannot be intercepted.
- `F2`: a warning raised before the handler is registered goes to stderr only; stdout contains only the usage text.

## 2. Option parser and defaults (`parser.php`, `ImportOptions::fromArguments`)

```text
--file a.csv                                  => file=a.csv dry_run=false format=text
--file a.csv --dry-run                        => file=a.csv dry_run=true format=text
--file=a.csv --format=json                    => file=a.csv dry_run=false format=json
--file a.csv --format json                    => file=a.csv dry_run=false format=json
--format=text --file a.csv                    => file=a.csv dry_run=false format=text
--dry-run --file=a=b.csv                      => file=a=b.csv dry_run=true format=text
--file a.csv --format=json --dry-run          => file=a.csv dry_run=true format=json
--file -                                      => usage: Option --file requires a value.
(no args)                                     => usage: Option --file is required.
--file --format=json                          => usage: Option --file requires a value.
--file                                        => usage: Option --file requires a value.
--file=                                       => usage: Option --file requires a value.
--file a.csv --format=Json                    => usage: Unsupported format. Use one of: json, text.
--file a.csv --format=                        => usage: Option --format requires a value.
--file a.csv --file b.csv                     => usage: Option --file was given more than once.
--file a.csv --format=json --format=text      => usage: Option --format was given more than once.
--file a.csv --dry-run=yes                    => usage: Option --dry-run does not take a value.
--file a.csv -x                               => usage: Unknown option.
--file a.csv pos                              => usage: Unexpected argument.
--file a.csv --password=hunter2               => usage: Unknown option.
--file -x                                     => usage: Option --file requires a value.
--file -                                      => usage: Option --file requires a value.
--file=-x.csv                                 => file=-x.csv dry_run=false format=text
--file ./-x.csv                               => file=./-x.csv dry_run=false format=text
--file=-                                      => file=- dry_run=false format=text
--file a.csv --format -x                      => usage: Option --format requires a value.
```

Default format is `text`; `--dry-run` defaults to false. Left-to-right validation: the first problem in argument order is reported, then a missing `--file`.

## 3. Injected faults with `--format=json` (`faultloop.sh` / `faults.php`)

Commands injected through the `Application` constructor raise a warning, a notice, a deprecation, an exception and a `TypeError`. Expected: exit 1, stdout empty, stderr holds only an operation id and the exception class; a warning silenced with `@` is not an error.

| command | exit | stdout | stderr (first line) |
|---|---|---|---|
| warning | 1 | `` | sync: error [internal_error]: An unexpected error occurred. operation=35cd9f31faaa2645 exception=ErrorException |
| notice | 1 | `` | sync: error [internal_error]: An unexpected error occurred. operation=07ab94ded7315a3e exception=ErrorException |
| deprecated | 1 | `` | sync: error [internal_error]: An unexpected error occurred. operation=26a41f0851fe1308 exception=ErrorException |
| throw | 1 | `` | sync: error [internal_error]: An unexpected error occurred. operation=4944c444a1ae61b2 exception=RuntimeException |
| typeerror | 1 | `` | sync: error [internal_error]: An unexpected error occurred. operation=19dd78f0ee5da724 exception=TypeError |
| suppressed | 0 | `{"rows":[]}` |  |
| ok | 0 | `{"rows":[]}` |  |
leak scan done

## 4. Output stream behaviour on non-blocking streams (`output.php`)

```text
1 slow reader: delivered=all bytes md5match=yes in 2.2s
2 stuck reader: OutputException after 4.0s (The output stream made no progress.)
3 closed stdout: OutputException
4 stderr unavailable: err() returned normally; usage error exit=2
```

These cases use non-blocking pipes (or closed streams). They show that partial writes are continued and that zero-progress writes are abandoned after about five seconds.

### 4b. Blocking stream with a stalled reader (`blocking.php`, run under `timeout 6`)

```text
exit=124
```

Exit 124 means `timeout` had to kill the process: with a blocking pipe whose reader never reads, `fwrite()` did not return within 6 seconds. The stall handling of section 4 does not apply to blocking streams, so a stalled reader can block output indefinitely. This is a known, documented limitation.

## 5. Regression of earlier tasks (re-run after the corrections)

- `docker/php/verify-runtime.php`: exit 0.
- HTTP: `/api/health` 200; unknown path 404; `POST /api/health` 405. The database-stopped 503 case was verified in the earlier run and is unaffected by these CLI-only changes.
- Handler mask (earlier run): a warning is converted to `ErrorException`; `@` suppressed errors are not.

## 6. Limitations

- Fatal errors, memory exhaustion and hard process termination cannot be intercepted: PHP exits with its own code (255 for a fatal) and may leave partial output. `display_errors=stderr` keeps their text off stdout.
- If a write to stdout fails after some output was already delivered, the failure is reported on stderr with exit 1, but the earlier output cannot be recalled.
- A blocking `fwrite()` to a stream whose reader has stopped is not bounded in time (section 4b). The retry limit applies only when a write makes no progress.
- The slow-reader and stuck-reader results depend on timing (about 2 s and 4 s here); they should be written with generous tolerances.
- A lone `-` and any separated value beginning with `-` are rejected as option-like; standard input is not supported.
- `bin/sync` has a shebang line; direct execution was not tested. It is run as `php bin/sync`.

## Appendix: harness sources

### cases.sh
```sh
#!/bin/sh
# Runs inside the api container (cwd /app). One row per scenario:
# id | arguments | exit | stdout bytes | stderr (first line)
cd /app
n=0
t() {
  n=$((n+1)); label="$1"; shift
  php bin/sync "$@" >/tmp/o 2>/tmp/e; code=$?
  printf '| %s | `%s` | %s | %s | %s |\n' "$label" "$*" "$code" "$(wc -c </tmp/o | tr -d ' ')" "$(head -n1 /tmp/e)"
}
echo "| id | arguments | exit | stdout bytes | stderr (first line) |"
echo "|---|---|---|---|---|"
F=sample/enrolments_sample.csv
# Recognised invocations (expected: exit 1 not_implemented, stdout empty)
t R1 create-schema
t R2 import --file $F
t R3 import --file $F --dry-run
t R4 import --file $F --format=json
t R5 import --file $F --format=text
t R6 import --file $F --format json
t R7 import --file=$F
t R8 import --dry-run --format=json --file $F
t R9 import --file /nonexistent/missing.csv
# Help (expected: exit 0, stdout non-empty)
t H1 --help
t H2 -h
# Usage errors (expected: exit 2, stdout empty)
t U01
t U02 frobnicate
t U03 import
t U04 import --dry-run
t U05 import --file
t U06 import --file --format=json
t U07 import --file=
t U08 import --file $F --format=xml
t U09 import --file $F --format=JSON
t U10 import --file $F --format
t U11 import --file $F --format=
t U12 import --file $F --verbose
t U13 import --file $F -x
t U14 import --file $F --dry-run=1
t U15 import --file $F --file $F
t U16 import --file $F --dry-run --dry-run
t U17 import --file $F --format=json --format=text
t U18 import --file $F --format=json --format=json
t U19 import --file $F extra
t U20 import --file $F --
t U21 create-schema --file $F
t U22 create-schema extra
t U23 --help extra
t U24 import --help
t U25 import --file $F --token=SECRETVALUE123
t U26 SECRETCMD=abc
# Hyphen-leading separated values (review correction 1)
t V1 import --file -x
t V2 import --file -
t V3 import --file=-x.csv
t V4 import --file ./-x.csv
t V5 import --file $F --format -x
t V6 import --file=-
# Secret-looking unrecognised tokens must never be echoed (review correction 2)
echo
echo "| id | arguments | exit | stdout bytes | stderr (first line) | secret echoed |"
echo "|---|---|---|---|---|---|"
k() {
  label="$1"; shift
  php bin/sync "$@" >/tmp/o 2>/tmp/e; code=$?
  if grep -q -i -E 'secret|abc123|hunter' /tmp/e; then leak=LEAK; else leak=none; fi
  printf '| %s | `%s` | %s | %s | %s | %s |\n' "$label" "$*" "$code" "$(wc -c </tmp/o | tr -d ' ')" "$(head -n1 /tmp/e)" "$leak"
}
k K1 SECRETCMD
k K2 SECRETCMD=abc123
k K3 import --file $F --secret-token
k K4 import --file $F --secret-token=abc123
k K5 import --file $F -sSECRETVAL
k K6 import --file $F SECRETARG
k K7 create-schema --secret-token=abc123
k K8 create-schema SECRETARG
k K9 import --file $F --password=hunter2
echo
# Robustness
printf '| E1 | `--help` with stdout to /dev/full | ' ; php bin/sync --help >/dev/full 2>/tmp/e; printf '%s | n/a | %s |\n' "$?" "$(head -n1 /tmp/e)"
printf '| E2 | `` (no command) with stderr closed | ' ; php bin/sync >/tmp/o 2>&-; printf '%s | %s | (stderr closed) |\n' "$?" "$(wc -c </tmp/o | tr -d ' ')"
printf '| E3 | `import --file x` with stderr closed | ' ; php bin/sync import --file x >/tmp/o 2>&-; printf '%s | %s | (stderr closed) |\n' "$?" "$(wc -c </tmp/o | tr -d ' ')"
printf '| E4 | `--help` with stdout closed | ' ; php bin/sync --help >&- 2>/tmp/e; printf '%s | n/a | %s |\n' "$?" "$(head -n1 /tmp/e)"
# Bootstrap failures (copies of bin/sync in a temp tree)
rm -rf /tmp/bs1 /tmp/bs2; mkdir -p /tmp/bs1/bin /tmp/bs2/bin /tmp/bs2/vendor
cp bin/sync /tmp/bs1/bin/sync; cp bin/sync /tmp/bs2/bin/sync
printf '<?php\nthrow new RuntimeException("SECRET-bootstrap-token /app/secret/path");\n' > /tmp/bs2/vendor/autoload.php
printf '| B1 | missing vendor/autoload.php | '; php /tmp/bs1/bin/sync --format=json >/tmp/o 2>/tmp/e; printf '%s | %s | %s |\n' "$?" "$(wc -c </tmp/o | tr -d ' ')" "$(head -n1 /tmp/e)"
printf '| B2 | autoloader throws during bootstrap | '; php /tmp/bs2/bin/sync --format=json >/tmp/o 2>/tmp/e; printf '%s | %s | %s |\n' "$?" "$(wc -c </tmp/o | tr -d ' ')" "$(head -n1 /tmp/e)"
printf 'B2 leak check (secret/path in stderr): '; if grep -q -E 'SECRET|/app/secret' /tmp/e; then echo LEAK; else echo none; fi
# Fatal parse error injected before the application runs
printf '<?php\n$x = ;\n' > /tmp/fatal.php
printf '| F1 | parse error via auto_prepend_file | '; php -d auto_prepend_file=/tmp/fatal.php bin/sync --help >/tmp/o 2>/tmp/e; printf '%s | %s | %s |\n' "$?" "$(wc -c </tmp/o | tr -d ' ')" "$(head -n1 /tmp/e | cut -c1-90)"
# Warning/deprecation emitted by PHP before the handler is registered
printf '<?php\necho $undefinedBeforeHandler;\n@trigger_error("x");\n' > /tmp/warn.php
printf '| F2 | warning via auto_prepend_file | '; php -d auto_prepend_file=/tmp/warn.php bin/sync --help >/tmp/o 2>/tmp/e; printf '%s | stdout starts: %s | %s |\n' "$?" "$(head -c 6 /tmp/o)" "$(head -n1 /tmp/e | cut -c1-80)"
```

### parser.php
```php
<?php
declare(strict_types=1);
require '/app/vendor/autoload.php';
use EnrolmentSync\Delivery\Cli\ImportOptions;
use EnrolmentSync\Delivery\Cli\UsageException;
$cases = [
  ['--file','a.csv'], ['--file','a.csv','--dry-run'], ['--file=a.csv','--format=json'], ['--file','a.csv','--format','json'],
  ['--format=text','--file','a.csv'], ['--dry-run','--file=a=b.csv'], ['--file','a.csv','--format=json','--dry-run'],
  ['--file','-'], [], ['--file','--format=json'], ['--file'], ['--file=',], ['--file','a.csv','--format=Json'],
  ['--file','a.csv','--format='], ['--file','a.csv','--file','b.csv'], ['--file','a.csv','--format=json','--format=text'],
  ['--file','a.csv','--dry-run=yes'], ['--file','a.csv','-x'], ['--file','a.csv','pos'], ['--file','a.csv','--password=hunter2'], ['--file','-x'], ['--file','-'], ['--file=-x.csv'], ['--file','./-x.csv'], ['--file=-'], ['--file','a.csv','--format','-x'],
];
foreach ($cases as $c) {
  $label = $c === [] ? '(no args)' : implode(' ', $c);
  try { $o = ImportOptions::fromArguments($c); printf("%-45s => file=%s dry_run=%s format=%s\n", $label, $o->file, $o->dryRun ? 'true' : 'false', $o->format); }
  catch (UsageException $e) { printf("%-45s => usage: %s\n", $label, $e->getMessage()); }
}
```

### faults.php
```php
<?php
declare(strict_types=1);
require '/app/vendor/autoload.php';
use EnrolmentSync\Delivery\Cli\{Application, Output};
use EnrolmentSync\Infrastructure\Runtime\WarningsAsExceptions;
(new WarningsAsExceptions())->register();
error_reporting(E_ALL); ini_set('display_errors', 'stderr');
$commands = [
  'warning' => static function (array $a, Output $o): int { $arr = []; $v = $arr['missing']; return 0; },
  'notice' => static function (array $a, Output $o): int { trigger_error('SECRET-notice', E_USER_NOTICE); return 0; },
  'deprecated' => static function (array $a, Output $o): int { trigger_error('SECRET-deprecated', E_USER_DEPRECATED); return 0; },
  'throw' => static function (array $a, Output $o): int { throw new RuntimeException('SECRET-token-abc /app/secret/path'); },
  'typeerror' => static function (array $a, Output $o): int { return strlen([]); },
  'suppressed' => static function (array $a, Output $o): int { $arr = []; $v = @$arr['missing']; $o->out('{"rows":[]}'); return 0; },
  'ok' => static function (array $a, Output $o): int { $o->out('{"rows":[]}'); return 0; },
];
exit((new Application(new Output(STDOUT, STDERR), $commands))->run($argv));
```

### faultloop.sh
```sh
#!/bin/sh
echo "| command | exit | stdout | stderr (first line) |"
echo "|---|---|---|---|"
for c in warning notice deprecated throw typeerror suppressed ok; do
  php /scratch/faults.php $c --format=json >/tmp/o 2>/tmp/e; code=$?
  printf '| %s | %s | `%s` | %s |\n' "$c" "$code" "$(cat /tmp/o)" "$(head -n1 /tmp/e)"
  if grep -q -E 'SECRET|/app/secret|Stack trace|#0 |Undefined array' /tmp/e; then echo "  LEAK in stderr for $c"; fi
done
echo "leak scan done"
```

### output.php
```php
<?php
declare(strict_types=1);
require '/app/vendor/autoload.php';
use EnrolmentSync\Delivery\Cli\{Application, Output, OutputException};
$payload = str_repeat('0123456789abcdef', 100000); // 1.6 MB

// 1. Non-blocking pipe to a slow reader: partial writes are continued to completion.
$p = proc_open(['sh', '-c', 'sleep 2; cat > /tmp/sink.out'], [0 => ['pipe', 'r']], $pipes);
stream_set_blocking($pipes[0], false);
$t = microtime(true);
(new Output($pipes[0], STDERR))->out($payload);
fclose($pipes[0]); proc_close($p);
printf("1 slow reader: delivered=%s md5match=%s in %.1fs\n", filesize('/tmp/sink.out') === strlen($payload) ? 'all bytes' : 'PARTIAL', md5_file('/tmp/sink.out') === md5($payload) ? 'yes' : 'NO', microtime(true) - $t);

// 2. Reader that never reads: gives up after sustained no progress.
$p = proc_open(['sh', '-c', 'sleep 20'], [0 => ['pipe', 'r']], $pipes);
stream_set_blocking($pipes[0], false);
$t = microtime(true);
try { (new Output($pipes[0], STDERR))->out($payload); echo "2 stuck reader: NO EXCEPTION\n"; }
catch (OutputException $e) { printf("2 stuck reader: OutputException after %.1fs (%s)\n", microtime(true) - $t, $e->getMessage()); }
proc_terminate($p); proc_close($p);

// 3. Closed stdout resource.
$closed = fopen('php://memory', 'w'); fclose($closed);
try { (new Output($closed, STDERR))->out('x'); echo "3 closed stdout: NO EXCEPTION\n"; }
catch (OutputException $e) { echo "3 closed stdout: OutputException\n"; }

// 4. stderr unusable: err() never throws, usage error still returns exit 2.
$closed2 = fopen('php://memory', 'w'); fclose($closed2);
$out = new Output(STDOUT, $closed2);
$out->err("diagnostic that cannot be delivered\n");
$app = new Application($out, []);
printf("4 stderr unavailable: err() returned normally; usage error exit=%d\n", $app->run(['sync']));
```

### blocking.php
```php
<?php
declare(strict_types=1);
// Demonstrates the documented limitation: a BLOCKING pipe whose reader never reads.
// Run under `timeout 6`; exit code 124 means the write was still blocked.
require '/app/vendor/autoload.php';
use EnrolmentSync\Delivery\Cli\{Output, OutputException};
$p = proc_open(['sh', '-c', 'sleep 30'], [0 => ['pipe', 'r']], $pipes); // blocking by default
$t = microtime(true);
try { (new Output($pipes[0], STDERR))->out(str_repeat('0123456789abcdef', 100000)); echo "returned\n"; }
catch (OutputException $e) { printf("OutputException after %.1fs\n", microtime(true) - $t); }
```
