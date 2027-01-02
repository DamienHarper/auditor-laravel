<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\Auditor\Exception\CheckpointDispatchException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointSigner;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Integrity\AuditAdopter;
use DH\Auditor\Provider\Eloquent\Persistence\Integrity\IntegrityManager;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;

/**
 * audit:integrity:adopt, the Artisan command of IntegrityManager::adopt() of the Eloquent provider, as the Doctrine
 * provider's AdoptAuditLogsCommand.
 */
final class AdoptAuditLogsCommand extends Command implements Isolatable
{
    protected $signature = 'audit:integrity:adopt
                            {models?* : Models (FQCN) whose audit table is adopted, every chained audit table by default}
                            {--batch-size='.AuditAdopter::BATCH_SIZE.' : Entries chained (or unchained, with --abandon) per transaction}
                            {--seal : Seal each adopted table right away (needs the signing key)}
                            {--dry-run : Count the entries to chain, change nothing}
                            {--abandon : Abandon the adoption in progress: the old entries it chained are unchained again}';

    protected $description = 'Chain the entries written before integrity was enabled, so that each chained audit table is one chain.';

    /**
     * Exit code of a run refused by --isolated: a failure, as the other auditor commands.
     */
    protected $isolatedExitCode = self::FAILURE;

    protected $help = <<<'HELP'
        The <info>%command.name%</info> command chains the entries of the chained audit tables that were written
        before "integrity" was enabled, in id order, then links the entries chained since after them.

          <info>php artisan %command.name% --dry-run</info>
          <info>php artisan %command.name% --seal</info>

        It freezes those entries as they are when it runs: a change made before proves nothing. It is refused
        once a table has a checkpoint: run it right after enabling "integrity", before the first seal. The old
        entries are chained by batches while the application keeps writing; an interrupted run goes on where it
        stopped. Until it is finished, no checkpoint of the table can be written: an adoption that cannot finish
        is abandoned with <info>--abandon</info>.
        HELP;

    public function handle(EloquentProvider $provider): int
    {
        $batchSize = $this->option('batch-size');
        if (!\is_string($batchSize) || 1 !== preg_match('/^[1-9]\d*$/D', $batchSize)) {
            $this->output->getErrorStyle()->error('The batch size must be a positive integer.');

            return self::INVALID;
        }

        $manager = new IntegrityManager($provider);
        $dryRun = true === $this->option('dry-run');
        $seal = true === $this->option('seal');
        $abandon = true === $this->option('abandon');
        if ($abandon && ($dryRun || $seal)) {
            $this->output->getErrorStyle()->error('--abandon cannot be combined with --dry-run or --seal.');

            return self::INVALID;
        }

        /** @var list<string> $models */
        $models = array_values(\array_map(static fn (string $model): string => mb_ltrim($model, '\\'), array_filter((array) $this->argument('models'), \is_string(...))));

        try {
            $tables = $manager->getChainedTables($models);
            if ($seal && !$dryRun && [] !== $tables) {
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

        if ($abandon) {
            return $this->abandon($manager, array_keys($tables), (int) $batchSize);
        }

        // a table that cannot be adopted does not stop the others
        $rows = [];
        $failed = false;
        foreach (array_keys($tables) as $auditTable) {
            try {
                [$old, $linked] = $manager->adopt($auditTable, (int) $batchSize, $dryRun);
            } catch (\Throwable $throwable) {
                $this->output->getErrorStyle()->error(\sprintf('The audit table "%s" could not be adopted: %s', $auditTable, $throwable->getMessage()));

                try {
                    $inProgress = $manager->hasAdoptionInProgress($auditTable);
                } catch (\Throwable) {
                    // the database cannot be read either (the cause of the failure, most of the time)
                    $inProgress = null;
                }

                if (false !== $inProgress) {
                    $this->output->getErrorStyle()->error(\sprintf('The adoption of "%s" %s: no checkpoint can be written until it is finished. Run the command again once the cause is fixed, or abandon it (--abandon).', $auditTable, $inProgress ? 'is in progress' : 'may be in progress (it could not be checked)'));
                }

                $failed = true;

                continue;
            }

            $sealed = '-';
            if ($seal && !$dryRun) {
                try {
                    $checkpoint = $manager->seal($auditTable);
                    $sealed = $checkpoint instanceof Checkpoint ? '#'.$checkpoint->id : 'already sealed';
                } catch (CheckpointDispatchException $checkpointDispatchException) {
                    // sealed: only its publication failed
                    $this->output->getErrorStyle()->error($checkpointDispatchException->getMessage());
                    $sealed = '#'.$checkpointDispatchException->checkpoint->id;
                    $failed = true;
                } catch (\Throwable $throwable) {
                    $this->output->getErrorStyle()->error(\sprintf('The audit table "%s" was adopted but could not be sealed: %s', $auditTable, $throwable->getMessage()));
                    $sealed = 'failed';
                    $failed = true;
                }
            }

            $rows[] = [$auditTable, $old, $linked, $sealed];
        }

        if ([] !== $rows) {
            $this->table(['Audit table', $dryRun ? 'Old entries to chain' : 'Old entries chained', $dryRun ? 'Entries to link again' : 'Entries linked again', 'Seal'], $rows);
        }

        if ($failed) {
            return self::FAILURE;
        }

        if (!$dryRun) {
            $configuration = $provider->getConfiguration();
            $signer = $configuration instanceof Configuration ? $configuration->getCheckpointSigner() : null;
            $this->info($seal || !$signer instanceof CheckpointSigner || !$signer->canSign()
                ? 'Adopted: run audit:verify to check the tables.'
                : 'Adopted: seal the tables (audit:checkpoint) to fix this state, then run audit:verify.');
        }

        return self::SUCCESS;
    }

    /**
     * @param list<string> $tables
     */
    private function abandon(IntegrityManager $manager, array $tables, int $batchSize): int
    {
        $rows = [];
        $failed = false;
        foreach ($tables as $auditTable) {
            try {
                $unchained = $manager->abandonAdoption($auditTable, $batchSize);
                $rows[] = [$auditTable, $unchained ?? 'no adoption in progress'];
            } catch (\Throwable $throwable) {
                $this->output->getErrorStyle()->error(\sprintf('The adoption of the audit table "%s" could not be abandoned: %s', $auditTable, $throwable->getMessage()));
                $failed = true;
            }
        }

        if ([] !== $rows) {
            $this->table(['Audit table', 'Old entries unchained again'], $rows);
        }

        if ($failed) {
            return self::FAILURE;
        }

        $this->info('Abandoned: the old entries are out of the chain again, run audit:verify to check the tables.');

        return self::SUCCESS;
    }
}
