<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Export\AuditExporter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Retention\RetentionPruner;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * audit:export, the Artisan command of the AuditExporter of the Eloquent provider, as the Doctrine provider's
 * ExportAuditLogsCommand.
 */
final class ExportAuditLogsCommand extends Command
{
    protected $signature = 'audit:export
                            {models?* : Models to export (FQCN), all the models you may view by default}
                            {--id= : Only the entries of this object id}
                            {--from= : Only the entries created on or after this date (e.g. 2026-01-01)}
                            {--to= : Only the entries created on or before this date (e.g. 2026-12-31 23:59:59)}
                            {--blame-id= : Only the entries of this user id}
                            {--format=ndjson : ndjson (one entry per line, for large exports), json or csv}
                            {--anonymize : Leave the blame out (user id, user, impersonator, IP and context)}
                            {--output= : Write to this file instead of the standard output}';

    protected $description = 'Export audit entries as NDJSON, JSON or CSV.';

    protected $help = <<<'HELP'
        The <info>%command.name%</info> command writes audit entries, model after model, most recent first:

          <info>php artisan %command.name% > audit.ndjson</info>
          <info>php artisan %command.name% 'App\Models\Post' --id=42 --format=json</info>
          <info>php artisan %command.name% --from=2026-01-01 --to='2026-01-31 23:59:59' --format=csv --output=audit.csv --anonymize</info>

        The entries are read through the reader: the "view" roles of the models and the "read_scope" option
        apply. Without models, the models you may not view are left out (and listed on the error output); a
        model named that cannot be read makes the command fail before anything is written. Dates are read in the auditor timezone; a date
        without time is its midnight. Each entry is written as Entry::toArray() (diffs and extra data as JSON in
        CSV). The file of --output is only created once the export can start, and deleted when the export
        fails. Errors are written to the error output, so that the standard output holds the export only.
        HELP;

    public function handle(EloquentProvider $provider): int
    {
        $timezone = new \DateTimeZone($provider->getAuditor()->getConfiguration()->timezone);
        $from = $this->date('from', $timezone);
        $to = $this->date('to', $timezone);
        if (false === $from || false === $to) {
            return self::FAILURE;
        }

        $models = array_values(array_unique(\array_map(
            static fn (string $model): string => mb_ltrim($model, '\\'),
            array_filter((array) $this->argument('models'), \is_string(...)),
        )));
        $format = $this->option('format');
        $path = $this->option('output');
        $path = \is_string($path) && '' !== $path ? $path : null;

        // opened at the first write: a failure before it leaves no file behind
        $stream = null;
        $open = static function () use (&$stream, $path) {
            if (null === $stream) {
                \assert(null !== $path);
                $handle = @fopen($path, 'w');
                if (false === $handle) {
                    throw new \RuntimeException(\sprintf('Cannot open the output file "%s".', $path));
                }

                $stream = $handle;
            }

            return $stream;
        };
        $write = null === $path
            ? function (string $data): void {
                // whatever the verbosity: -q and --silent must not empty the export (--silent drops even the
                // messages of the quiet verbosity, so it is lifted to it for the write)
                $output = $this->output->getOutput();
                $verbosity = $output->getVerbosity();
                $output->setVerbosity(max($verbosity, OutputInterface::VERBOSITY_QUIET));

                try {
                    $output->write($data, false, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
                } finally {
                    $output->setVerbosity($verbosity);
                }
            }
        : static function (string $data) use ($open): void {
            if (false === fwrite($open(), $data)) {
                throw new \RuntimeException('Failed to write to the output file.');
            }
        };
        // a partial export (a JSON array without its end, a cut CSV) must not pass for a complete one
        $discard = static function () use (&$stream, $path): void {
            if (null !== $stream) {
                fclose($stream);
                $stream = null;
                \assert(null !== $path);
                @unlink($path);
            }
        };

        if ([] === $models) {
            $this->warnAboutUnreadableModels($provider);
        }

        try {
            $count = new AuditExporter($provider)->export(
                $write,
                \is_string($format) ? $format : '',
                $models,
                $this->stringOption($this->option('id')),
                $from,
                $to,
                $this->stringOption($this->option('blame-id')),
                true === $this->option('anonymize'),
            );

            if (null !== $path) {
                // an export without entry still creates its file (empty, as a CSV without entry)
                $open();
            }
        } catch (AccessDeniedException|InvalidArgumentException|\JsonException|\RuntimeException $exception) {
            $discard();
            $this->printError($exception->getMessage());

            return self::FAILURE;
        } catch (\Throwable $throwable) {
            $discard();

            throw $throwable;
        } finally {
            if (null !== $stream) {
                fclose($stream);
            }
        }

        if (null !== $path) {
            $this->info(\sprintf('%d entr%s exported to %s.', $count, 1 === $count ? 'y' : 'ies', $path));
        }

        return self::SUCCESS;
    }

    /**
     * The date of the option, read in the auditor timezone: null without it, false (after printing the error) when
     * invalid.
     */
    private function date(string $option, \DateTimeZone $timezone): \DateTimeImmutable|false|null
    {
        $value = $this->stringOption($this->option($option));
        if (null === $value) {
            return null;
        }

        try {
            return new \DateTimeImmutable($value, $timezone);
        } catch (\Exception) {
            $this->printError(\sprintf('Invalid date for --%s: "%s". Use a date such as 2026-01-31 or 2026-01-31 23:59:59.', $option, $value));

            return false;
        }
    }

    /**
     * Without models, the exporter leaves out the models the current user may not view: an Artisan command has no
     * user, so the models that set "view" abilities are left out, which an archive must not miss silently.
     */
    private function warnAboutUnreadableModels(EloquentProvider $provider): void
    {
        $unreadable = array_values(array_diff(
            new RetentionPruner($provider)->getAuditableEntities(),
            new Reader($provider)->getReadableEntities(),
        ));
        if ([] !== $unreadable) {
            $this->output->getErrorStyle()->writeln(\sprintf('<comment>Left out, you may not view their entries: %s.</comment>', implode(', ', $unreadable)));
        }
    }

    /**
     * Prints the error on the error output: the standard output may be the export.
     */
    private function printError(string $message): void
    {
        $this->output->getErrorStyle()->writeln(\sprintf('<error>%s</error>', $message));
    }

    private function stringOption(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? $value : null;
    }
}
