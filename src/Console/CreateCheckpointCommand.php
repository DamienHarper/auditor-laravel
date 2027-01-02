<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\Auditor\Exception\CheckpointDispatchException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Integrity\IntegrityManager;
use DH\AuditorLaravel\AuditorServiceProvider;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;

/**
 * audit:checkpoint, the Artisan command of the IntegrityManager of the Eloquent provider, as the Doctrine provider's
 * CreateCheckpointCommand; scheduled by "auditor.integrity.checkpoint.schedule".
 */
final class CreateCheckpointCommand extends Command implements Isolatable
{
    protected $signature = 'audit:checkpoint
                            {models?* : Models (FQCN) whose audit table is sealed, every chained audit table by default}';

    protected $description = 'Seal the chained audit tables with a signed checkpoint of their last entry, then timestamp the checkpoints.';

    /**
     * Exit code of a run refused by --isolated: a failure, as the other auditor commands.
     */
    protected $isolatedExitCode = self::FAILURE;

    protected $help = <<<'HELP'
        The <info>%command.name%</info> command writes a "seal" checkpoint for each chained audit table: the id
        and the hash of its last entry, signed with "auditor.integrity.signing_key" (Ed25519). A table whose
        last entry is already sealed is left as it is.

          <info>php artisan %command.name%</info>
          <info>php artisan %command.name% 'App\Models\Payment'</info>

        Entries can only be removed or rewritten without a trace after the last seal: schedule it with
        "auditor.integrity.checkpoint.schedule". Each checkpoint is dispatched as a CheckpointCreatedEvent
        once committed, so that a listener can publish it outside of the database ("auditor.integrity.anchor"),
        then timestamped by each authority of "auditor.integrity.timestamp.authorities" (those an authority
        missed included): an authority that fails is reported, the next run tries again. With
        "auditor.integrity.anchor.path", the checkpoints missing from the file (a publication that failed) are
        then appended to it.
        HELP;

    public function handle(EloquentProvider $provider): int
    {
        $manager = new IntegrityManager($provider);

        /** @var list<string> $models */
        $models = array_values(\array_map(static fn (string $model): string => mb_ltrim($model, '\\'), array_filter((array) $this->argument('models'), \is_string(...))));

        try {
            $tables = $manager->getChainedTables($models);
            if ([] !== $tables) {
                $manager->assertCanSeal();
            }
        } catch (InvalidArgumentException|\LogicException $exception) {
            $this->output->getErrorStyle()->error($exception->getMessage());

            return self::FAILURE;
        }

        if ([] === $tables) {
            $this->output->getErrorStyle()->warning('No audit table is chained: enable the "integrity" option of auditor or of a model.');

            return self::SUCCESS;
        }

        $anchorPath = AuditorServiceProvider::integrityOptions($this->laravel->make('config')->get('auditor.integrity'))['anchor']['path'];
        $log = null === $anchorPath ? null : new NdjsonCheckpointLog($anchorPath);

        // a table that cannot be sealed does not stop the others
        $rows = [];
        $failed = false;
        foreach (array_keys($tables) as $auditTable) {
            try {
                $checkpoint = $manager->seal($auditTable);
            } catch (CheckpointDispatchException $checkpointDispatchException) {
                // sealed: only its publication failed
                $checkpoint = $checkpointDispatchException->checkpoint;
                $this->output->getErrorStyle()->error($checkpointDispatchException->getMessage());
                $failed = true;
            } catch (\Throwable $throwable) {
                $this->output->getErrorStyle()->error(\sprintf('The audit table "%s" could not be sealed: %s', $auditTable, $throwable->getMessage()));
                $failed = true;
                // its earlier checkpoints are still timestamped and anchored
                $checkpoint = false;
            }

            // the checkpoints of the table not timestamped yet, this one and those an earlier run could not timestamp
            try {
                [$timestamped, $timestampFailures] = $manager->timestamp($auditTable);
            } catch (\Throwable $throwable) {
                [$timestamped, $timestampFailures] = [[], []];
                $this->output->getErrorStyle()->error(\sprintf('The checkpoints of "%s" could not be timestamped: %s', $auditTable, $throwable->getMessage()));
                $failed = true;
            }

            foreach ($timestampFailures as $timestampFailure) {
                $this->output->getErrorStyle()->error(\sprintf('The checkpoints of "%s" could not all be timestamped: %s', $auditTable, $timestampFailure->getMessage()));
                $failed = true;
            }

            // the checkpoints missing from the anchored copy (a publication that failed, in this run or an earlier one),
            // never to a copy that does not exist: it is not written again from the database
            if ($log instanceof NdjsonCheckpointLog) {
                try {
                    // a table never sealed (its seal failed) has nothing to anchor
                    $checkpoints = $manager->getCheckpoints($auditTable);
                    if ([] === $checkpoints) {
                        $published = [];
                    } elseif (!$log->exists()) {
                        $this->output->getErrorStyle()->warning(\sprintf('The anchored copy does not exist, although "%s" has checkpoints: create it empty to append them, unless it was deleted.', $auditTable));
                        $published = [];
                    } else {
                        $published = $log->publishMissing($checkpoints);
                    }

                    if ([] !== $published) {
                        $this->output->getErrorStyle()->warning(\sprintf('%d checkpoint(s) of "%s" missing from the anchored copy appended to it.', \count($published), $auditTable));
                    }
                } catch (\Throwable $throwable) {
                    $this->output->getErrorStyle()->error(\sprintf('The checkpoints of "%s" could not be appended to the anchored copy: %s', $auditTable, $throwable->getMessage()));
                    $failed = true;
                }
            }

            $rows[] = match (true) {
                $checkpoint instanceof Checkpoint => [$auditTable, $checkpoint->id ?? '-', $checkpoint->entryId ?? '-', $checkpoint->keyId ?? '-', \count($timestamped)],
                false === $checkpoint => [$auditTable, 'not sealed', '-', '-', \count($timestamped)],
                default => [$auditTable, 'already sealed', '-', '-', \count($timestamped)],
            };
        }

        // every table is listed, sealed or not
        $this->table(['Audit table', 'Checkpoint', 'Sealed entry', 'Key', 'Timestamps added'], $rows);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
