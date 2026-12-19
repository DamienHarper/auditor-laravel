<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\Auditor\Event\ChainVerifiedEvent;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Integrity\IntegrityReport;
use DH\Auditor\Integrity\Violation;
use DH\Auditor\Integrity\ViolationKind;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Integrity\IntegrityManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * audit:verify, the Artisan command of the IntegrityManager of the Eloquent provider, as the Doctrine provider's
 * VerifyAuditLogsCommand.
 */
final class VerifyAuditLogsCommand extends Command
{
    protected $signature = 'audit:verify
                            {models?* : Models (FQCN) whose audit table is verified, every chained audit table by default}
                            {--from-last-seal : Verify the entries written after the last seal of each table only (faster; the seal itself is checked)}
                            {--anchor= : File of an anchored copy of the checkpoints (auditor.integrity.anchor.path) to compare with}
                            {--dispatch-events : Dispatch a ChainVerifiedEvent per table (the scheduled run does)}
                            {--format=text : Output format: text or json}';

    protected $description = 'Verify the chains and the checkpoints of the chained audit tables.';

    protected $help = <<<'HELP'
        The <info>%command.name%</info> command recomputes the hash of every entry of the chained audit tables
        (the "integrity" option) and checks the link of each entry to the one before it, the head of each
        table and its signed checkpoints.

          <info>php artisan %command.name%</info>
          <info>php artisan %command.name% 'App\Models\Payment' --from-last-seal</info>
          <info>php artisan %command.name% --format=json</info>
          <info>php artisan %command.name% --anchor=/mnt/worm/audit-checkpoints.ndjson</info>

        It fails (exit code 1) when it finds a modified, deleted, inserted or reordered entry, or a checkpoint
        that does not match. Entries written before the table was chained are reported as a notice. The
        entries are read by pages and the command can run while entries are written.
        HELP;

    public function handle(EloquentProvider $provider): int
    {
        $format = $this->option('format');
        if (!\in_array($format, ['text', 'json'], true)) {
            $this->output->getErrorStyle()->error(\sprintf('The format must be "text" or "json", "%s" given.', \is_string($format) ? $format : get_debug_type($format)));

            return self::INVALID;
        }

        $manager = new IntegrityManager($provider);

        /** @var list<string> $models */
        $models = array_values(array_map(static fn (string $model): string => mb_ltrim($model, '\\'), array_filter((array) $this->argument('models'), \is_string(...))));

        try {
            $tables = $manager->getChainedTables($models);
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->output->getErrorStyle()->error($invalidArgumentException->getMessage());

            return self::FAILURE;
        }

        if ([] === $tables) {
            // on the error output: the standard output holds the JSON report alone
            $this->output->getErrorStyle()->warning('No audit table is chained: enable the "integrity" option of auditor or of a model.');

            return 'json' === $format ? $this->json([]) : self::SUCCESS;
        }

        // a copy that cannot be read does not stop the verification: the tables are verified without it, and each
        // report says so (anchor_unavailable), so that the verification fails
        $log = null;
        $anchored = null;
        $unreadable = false;
        $anchor = $this->option('anchor');
        if (\is_string($anchor) && '' !== $anchor) {
            $log = new NdjsonCheckpointLog($anchor);

            try {
                // created empty when the copy is set up: until then, a table without checkpoint has nothing to compare
                $anchored = $log->exists() ? $log->read() : null;
            } catch (InvalidArgumentException $invalidArgumentException) {
                $this->output->getErrorStyle()->error($invalidArgumentException->getMessage().' The tables are verified without it.');
                $unreadable = true;
            }
        }

        $reports = [];
        // a listener that fails (an alert that cannot be sent) does not stop the others: it fails the command
        $listenerFailed = false;
        foreach (array_keys($tables) as $auditTable) {
            try {
                $report = $manager->verify($auditTable, true === $this->option('from-last-seal'), $anchored);
                if ($unreadable) {
                    $report->add(new Violation(ViolationKind::AnchorUnavailable, \sprintf('The anchored copy "%s" cannot be read: the table was verified without it.', $anchor)));
                } elseif ($log instanceof NdjsonCheckpointLog && null === $anchored && [] !== $manager->getCheckpoints($auditTable)) {
                    $report->add(new Violation(ViolationKind::AnchorUnavailable, \sprintf('The anchored copy "%s" does not exist, although the table has checkpoints: they were never published, or the copy was deleted.', $anchor)));
                }
            } catch (\Throwable $throwable) {
                // a table that cannot be verified does not stop the others: it is reported as unverifiable, in the
                // event too, so that the listeners that alert on a violation alert on it
                $this->output->getErrorStyle()->error(\sprintf('The audit table "%s" could not be verified: %s', $auditTable, $throwable->getMessage()));
                $report = new IntegrityReport($auditTable);
                $report->add(new Violation(ViolationKind::Unverifiable, \sprintf('The table could not be verified: %s', $throwable->getMessage())));
            }

            if (true === $this->option('dispatch-events')) {
                try {
                    Event::dispatch(new ChainVerifiedEvent($report));
                } catch (\Throwable $throwable) {
                    $listenerFailed = true;
                    $this->output->getErrorStyle()->error(\sprintf('A listener of ChainVerifiedEvent failed for the audit table "%s": %s', $auditTable, $throwable->getMessage()));
                }
            }

            $reports[] = $report;
        }

        if ('json' === $format) {
            return $this->json($reports, $listenerFailed);
        }

        $valid = !$listenerFailed;
        foreach ($reports as $report) {
            $valid = $this->text($report) && $valid;
        }

        return $valid ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param list<IntegrityReport> $reports
     * @param bool                  $listenerFailed whether a listener of ChainVerifiedEvent failed: the command fails
     */
    private function json(array $reports, bool $listenerFailed = false): int
    {
        $valid = array_all($reports, static fn (IntegrityReport $report): bool => $report->isValid());
        $this->output->writeln(json_encode([
            'valid' => $valid,
            'tables' => array_map(static fn (IntegrityReport $report): array => $report->toArray(), $reports),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

        return $valid && !$listenerFailed ? self::SUCCESS : self::FAILURE;
    }

    private function text(IntegrityReport $report): bool
    {
        $this->newLine();
        $this->line(\sprintf('<comment>%s</comment>', $report->auditTable));
        $this->line(\sprintf(
            '%d chained entries, %d checkpoints%s%s%s%s.',
            $report->entries,
            $report->checkpoints,
            $report->timestampedCheckpoints > 0 ? \sprintf(' (%d timestamped, the latest on %s UTC)', $report->timestampedCheckpoints, $report->lastTimestamp?->format('Y-m-d H:i:s')) : '',
            $report->anchoredCheckpoints > 0 ? \sprintf(', %d found in the anchored copy', $report->anchoredCheckpoints) : '',
            $report->redactedEntries > 0 ? \sprintf(', %d redacted entries', $report->redactedEntries) : '',
            null === $report->lastEntryId ? '' : \sprintf(', last entry #%d', $report->lastEntryId),
        ));

        foreach ($report->getNotices() as $notice) {
            $this->warn($notice->message);
        }

        if ($report->isValid()) {
            $this->info('The chain is intact.');

            return true;
        }

        $this->table(
            ['Finding', 'Entry', 'Checkpoint', 'Message'],
            array_map(static fn (Violation $violation): array => [
                $violation->kind->value,
                $violation->entryId ?? '-',
                $violation->checkpointId ?? '-',
                $violation->message,
            ], $report->getViolations()),
        );

        $shown = \count($report->getViolations());
        $this->error(\sprintf('%d findings%s.', $report->violationCount(), $report->violationCount() > $shown ? \sprintf(' (first %d shown)', $shown) : ''));

        return false;
    }
}
