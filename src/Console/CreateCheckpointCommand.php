<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\Auditor\Exception\CheckpointDispatchException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Integrity\IntegrityManager;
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
        missed included): an authority that fails is reported, the next run tries again.
        HELP;

    public function handle(EloquentProvider $provider): int
    {
        $manager = new IntegrityManager($provider);

        /** @var list<string> $models */
        $models = array_values(array_map(static fn (string $model): string => mb_ltrim($model, '\\'), array_filter((array) $this->argument('models'), \is_string(...))));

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

                continue;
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

            $rows[] = $checkpoint instanceof Checkpoint
                ? [$auditTable, $checkpoint->id ?? '-', $checkpoint->entryId ?? '-', $checkpoint->keyId ?? '-', \count($timestamped)]
                : [$auditTable, 'already sealed', '-', '-', \count($timestamped)];
        }

        if ([] !== $rows) {
            $this->table(['Audit table', 'Checkpoint', 'Sealed entry', 'Key', 'Timestamps added'], $rows);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
