<?php

declare(strict_types=1);

namespace EnrolmentSync\Delivery\Cli;

/**
 * Options of the `import` command. Pure parsing and validation; no I/O.
 *
 * Grammar: `--file <path>` or `--file=<path>`, `--format json|text` or
 * `--format=json|text` (default text) and the bare flag `--dry-run`. Every
 * option may appear at most once. A separated value that begins with `-` is
 * treated as a missing value, because it is indistinguishable from an option;
 * a path that begins with a hyphen is given as `--file=-x.csv` or `--file ./-x.csv`.
 * Problems are reported in argument order, then a missing `--file`.
 */
final readonly class ImportOptions
{
    public const FORMATS = ['json', 'text'];
    public const DEFAULT_FORMAT = 'text';

    public function __construct(
        public string $file,
        public bool $dryRun,
        public string $format
    ) {
    }

    /**
     * @param list<string> $arguments
     * @throws UsageException
     */
    public static function fromArguments(array $arguments): self
    {
        $file = null;
        $format = null;
        $dryRun = false;
        $seen = [];
        $count = count($arguments);

        for ($i = 0; $i < $count; $i++) {
            $argument = $arguments[$i];
            [$name, $inline] = str_contains($argument, '=') ? explode('=', $argument, 2) : [$argument, null];

            if (!in_array($name, ['--file', '--format', '--dry-run'], true)) {
                if (str_starts_with($argument, '-')) {
                    throw UsageException::unknownOption($argument);
                }

                throw new UsageException('Unexpected argument.');
            }
            if (isset($seen[$name])) {
                throw new UsageException(sprintf('Option %s was given more than once.', $name));
            }
            $seen[$name] = true;

            if ($name === '--dry-run') {
                if ($inline !== null) {
                    throw new UsageException('Option --dry-run does not take a value.');
                }
                $dryRun = true;
                continue;
            }

            if ($inline === null) {
                $next = $arguments[$i + 1] ?? null;
                if ($next === null || str_starts_with($next, '-')) {
                    throw new UsageException(sprintf('Option %s requires a value.', $name));
                }
                $inline = $next;
                $i++;
            }
            if ($inline === '') {
                throw new UsageException(sprintf('Option %s requires a value.', $name));
            }

            if ($name === '--file') {
                $file = $inline;
                continue;
            }

            if (!in_array($inline, self::FORMATS, true)) {
                throw new UsageException('Unsupported format. Use one of: json, text.');
            }
            $format = $inline;
        }

        if ($file === null) {
            throw new UsageException('Option --file is required.');
        }

        return new self($file, $dryRun, $format ?? self::DEFAULT_FORMAT);
    }
}
