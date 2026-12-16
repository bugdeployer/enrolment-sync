# Task 03 — CLI verification scenarios

Executed on 2026-12-16 inside the project's `api` container (PHP 8.4.28, `memory_limit=128M`) against branch `feat/03-cli-initialization`. Task 04 must turn these scenarios into automated regression tests (PHPUnit contract tests that run `php bin/sync` as a subprocess, plus in-process tests for `ImportOptions`, `Output` and `Application`).

Exit codes: 0 completed (including rejected rows), 2 invalid invocation, 1 any other failure. A valid invocation with a missing, inaccessible or malformed input file is exit 1, not 2; file access is not checked yet (the intake tasks own it), so `import --file /nonexistent/missing.csv` currently reports `not_implemented` (case R9).

## How to run

The harness files are listed in the appendix. Save them in a directory (here `$SCRATCH`) and run:

```powershell
docker compose run --rm --no-deps -v "${SCRATCH}:/scratch:ro" api sh /scratch/cases.sh
docker compose run --rm --no-deps -v "${SCRATCH}:/scratch:ro" api php /scratch/parser.php
docker compose run --rm --no-deps -v "${SCRATCH}:/scratch:ro" api sh /scratch/faultloop.sh
docker compose run --rm --no-deps -v "${SCRATCH}:/scratch:ro" api php /scratch/output.php
```

## 1. Command-line scenarios (`cases.sh`)

Expected: `R*` exit 1 with stdout empty and `not_implemented` on stderr; `H*` exit 0 with usage on stdout and empty stderr; `U*` exit 2 with stdout empty and a `usage_error` on stderr that never echoes argument values; `E*` and `B*` as described below. Observed results:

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
| U02 | `frobnicate` | 2 | 0 | sync: error [usage_error]: Unknown command 'frobnicate'. |
| U03 | `import` | 2 | 0 | sync: error [usage_error]: Option --file is required. |
| U04 | `import --dry-run` | 2 | 0 | sync: error [usage_error]: Option --file is required. |
| U05 | `import --file` | 2 | 0 | sync: error [usage_error]: Option --file requires a value. |
| U06 | `import --file --format=json` | 2 | 0 | sync: error [usage_error]: Option --file requires a value. |
| U07 | `import --file=` | 2 | 0 | sync: error [usage_error]: Option --file requires a value. |
| U08 | `import --file sample/enrolments_sample.csv --format=xml` | 2 | 0 | sync: error [usage_error]: Unsupported format. Use one of: json, text. |
| U09 | `import --file sample/enrolments_sample.csv --format=JSON` | 2 | 0 | sync: error [usage_error]: Unsupported format. Use one of: json, text. |
| U10 | `import --file sample/enrolments_sample.csv --format` | 2 | 0 | sync: error [usage_error]: Option --format requires a value. |
| U11 | `import --file sample/enrolments_sample.csv --format=` | 2 | 0 | sync: error [usage_error]: Option --format requires a value. |
| U12 | `import --file sample/enrolments_sample.csv --verbose` | 2 | 0 | sync: error [usage_error]: Unknown option '--verbose'. |
| U13 | `import --file sample/enrolments_sample.csv -x` | 2 | 0 | sync: error [usage_error]: Unknown option '-x'. |
| U14 | `import --file sample/enrolments_sample.csv --dry-run=1` | 2 | 0 | sync: error [usage_error]: Option --dry-run does not take a value. |
| U15 | `import --file sample/enrolments_sample.csv --file sample/enrolments_sample.csv` | 2 | 0 | sync: error [usage_error]: Option --file was given more than once. |
| U16 | `import --file sample/enrolments_sample.csv --dry-run --dry-run` | 2 | 0 | sync: error [usage_error]: Option --dry-run was given more than once. |
| U17 | `import --file sample/enrolments_sample.csv --format=json --format=text` | 2 | 0 | sync: error [usage_error]: Option --format was given more than once. |
| U18 | `import --file sample/enrolments_sample.csv --format=json --format=json` | 2 | 0 | sync: error [usage_error]: Option --format was given more than once. |
| U19 | `import --file sample/enrolments_sample.csv extra` | 2 | 0 | sync: error [usage_error]: Unexpected argument. |
| U20 | `import --file sample/enrolments_sample.csv --` | 2 | 0 | sync: error [usage_error]: Unknown option '--'. |
| U21 | `create-schema --file sample/enrolments_sample.csv` | 2 | 0 | sync: error [usage_error]: Unknown option '--file'. |
| U22 | `create-schema extra` | 2 | 0 | sync: error [usage_error]: Unexpected argument. |
| U23 | `--help extra` | 2 | 0 | sync: error [usage_error]: Help does not accept additional arguments. |
| U24 | `import --help` | 2 | 0 | sync: error [usage_error]: Unknown option '--help'. |
| U25 | `import --file sample/enrolments_sample.csv --token=SECRETVALUE123` | 2 | 0 | sync: error [usage_error]: Unknown option '--token'. |
| U26 | `SECRETCMD=abc` | 2 | 0 | sync: error [usage_error]: Unknown command 'SECRETCMD'. |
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
- `U25` and `U26`: values such as `--token=SECRETVALUE123` and `SECRETCMD=abc` are never echoed; only the part before `=` is. `U26` first reported `SECRETCMDabc` (the characters after `=` survived sanitising); fixed in commit `fix: omit value part of unknown command names from usage errors` and re-run.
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
--file -                                      => file=- dry_run=false format=text
(no args)                                     => usage: Option --file is required.
--file --format=json                          => usage: Option --file requires a value.
--file                                        => usage: Option --file requires a value.
--file=                                       => usage: Option --file requires a value.
--file a.csv --format=Json                    => usage: Unsupported format. Use one of: json, text.
--file a.csv --format=                        => usage: Option --format requires a value.
--file a.csv --file b.csv                     => usage: Option --file was given more than once.
--file a.csv --format=json --format=text      => usage: Option --format was given more than once.
--file a.csv --dry-run=yes                    => usage: Option --dry-run does not take a value.
--file a.csv -x                               => usage: Unknown option '-x'.
--file a.csv pos                              => usage: Unexpected argument.
--file a.csv --password=hunter2               => usage: Unknown option '--password'.
```

Default format is `text`; `--dry-run` defaults to false. Left-to-right validation: the first problem in argument order is reported, then a missing `--file`.

## 3. Injected faults with `--format=json` (`faultloop.sh` / `faults.php`)

Commands injected through the `Application` constructor raise a warning, a notice, a deprecation, an exception and a `TypeError`. Expected: exit 1, stdout empty, stderr holds only an operation id and the exception class; a warning silenced with `@` is not an error.

| command | exit | stdout | stderr (first line) |
|---|---|---|---|
| warning | 1 | `` | sync: error [internal_error]: An unexpected error occurred. operation=abf4a35589c2b7de exception=ErrorException |
| notice | 1 | `` | sync: error [internal_error]: An unexpected error occurred. operation=6cb9cd4c858caad9 exception=ErrorException |
| deprecated | 1 | `` | sync: error [internal_error]: An unexpected error occurred. operation=389508a5b4507f8b exception=ErrorException |
| throw | 1 | `` | sync: error [internal_error]: An unexpected error occurred. operation=35b367010468205c exception=RuntimeException |
| typeerror | 1 | `` | sync: error [internal_error]: An unexpected error occurred. operation=11ed9e1e5fcc7452 exception=TypeError |
| suppressed | 0 | `{"rows":[]}` |  |
| ok | 0 | `{"rows":[]}` |  |
leak scan done

## 4. Output stream behaviour (`output.php`)

```text
1 slow reader: delivered=all bytes md5match=yes in 2.0s
2 stuck reader: OutputException after 4.0s (The output stream made no progress.)
3 closed stdout: OutputException
4 stderr unavailable: err() returned normally; usage error exit=2
```

## 5. Regression of earlier tasks (same session)

- `docker/php/verify-runtime.php`: all checks `[ok]`, exit 0.
- HTTP after extracting `WarningsAsExceptions`: `/api/health` 200; unknown path 404; `POST /api/health` 405; with the database stopped 503 `database_unavailable`, 200 again after restart. The database port remains unpublished (`PortBindings` is `{}`).
- Handler mask: a warning is converted to `ErrorException`; `@` suppressed errors are not.

## 6. Limitations

- Fatal errors, memory exhaustion and hard process termination cannot be intercepted: PHP exits with its own code (255 for a fatal) and may leave partial output. `display_errors=stderr` keeps their text off stdout.
- If a write to stdout fails after some output was already delivered, the failure is reported on stderr with exit 1, but the earlier output cannot be recalled.
- The slow-reader and stuck-reader results depend on timing (about 2 s and 4 s here); they should be written with generous tolerances.
- `bin/sync` has a shebang line; a Windows checkout that converts it to CRLF is not affected when run as `php bin/sync`, and direct execution was not tested.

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
  ['--file','a.csv','--dry-run=yes'], ['--file','a.csv','-x'], ['--file','a.csv','pos'], ['--file','a.csv','--password=hunter2'],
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
