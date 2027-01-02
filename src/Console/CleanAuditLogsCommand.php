<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\Auditor\Exception\CheckpointDispatchException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\RetentionPolicy;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Retention\RetentionPruner;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Tests\Console\CleanAuditLogsCommandTest;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Database\Query\Builder;

/**
 * audit:clean, the Artisan command of the RetentionPruner of the Eloquent provider, as the Doctrine provider's
 * CleanAuditLogsCommand: a global cutoff, overridden by the retention policies of the models ("max_age",
 * "max_entries"), or the policies only (--policies, what the scheduled run does).
 *
 * @see CleanAuditLogsCommandTest
 */
final class CleanAuditLogsCommand extends Command implements Isolatable
{
    use ConfirmableTrait;

    /**
     * Entries kept when neither "keep" nor --date is given: the last 12 months, as the Doctrine provider's command.
     */
    public const string DEFAULT_KEEP = 'P12M';

    protected $signature = 'audit:clean
                            {keep? : Entries to keep, as an ISO 8601 duration (P12M by default: the last 12 months, P7D: the last 7 days)}
                            {--date= : Delete the entries created before this date instead (e.g. 2026-01-31)}
                            {--policies : Apply the retention policies of the models only (and retention.default_max_age), without global cutoff}
                            {--i|include=* : Models to clean (FQCN), all by default}
                            {--x|exclude=* : Models not to clean (FQCN)}
                            {--dry-run : Compute the DELETE statements without running them}
                            {--dump-sql : Print the DELETE statements}
                            {--force : Do not ask for confirmation in production}';

    protected $description = 'Delete the old audit entries, following the retention policies of the models.';

    protected $help = <<<'HELP'
        The <info>%command.name%</info> command deletes the audit entries created before a cutoff:

          <info>php artisan %command.name%</info>                       # keeps the last 12 months
          <info>php artisan %command.name% P90D</info>                  # keeps the last 90 days
          <info>php artisan %command.name% --date=2026-01-01</info>     # deletes the entries created before this date
          <info>php artisan %command.name% --include='App\Models\Post' --dry-run --dump-sql</info>

        A model with a "max_age" retention policy (the model option or #[Auditable(maxAge: ...)]) uses its own
        cutoff instead, even with --date; with "max_entries", only its most recent entries are kept, on top of the
        age rule. Models that share an audit table are cleaned together, with the policy of the one that has one.
        With --policies, only these policies apply (and retention.default_max_age, for the models without
        "max_age"): a model without policy is left alone. The rows of the audit root index whose entry is gone are
        deleted too. Dates are compared in the auditor timezone. Every policy is checked before anything is deleted.
        In production, the command asks for confirmation unless --force is given. With --isolated, a run started
        while another one runs does nothing.
        HELP;

    public function handle(EloquentProvider $provider): int
    {
        $pruner = new RetentionPruner($provider);
        $policiesOnly = true === $this->option('policies');

        if ($policiesOnly && (null !== $this->argument('keep') || null !== $this->option('date'))) {
            $this->error('--policies applies the retention policies of the models only: it cannot be combined with a "keep" duration nor --date.');

            return self::FAILURE;
        }

        $cutoff = $policiesOnly ? $this->defaultCutoff($pruner) : $this->cutoff($pruner);
        if (false === $cutoff) {
            return self::FAILURE;
        }

        $entities = $this->entities($provider, $pruner);
        if (null === $entities) {
            return self::FAILURE;
        }

        if ([] === $entities) {
            $this->warn(match (true) {
                [] === $provider->getConfiguration()->getEntities() => 'No entities configured. Nothing to clean.',
                [] === $pruner->getAuditableEntities() => 'Every configured entity is disabled and has no audit table (skip_disabled_entities). Nothing to clean.',
                default => 'Every model is excluded (--exclude). Nothing to clean.',
            });

            return self::SUCCESS;
        }

        try {
            // the selection holds every model of the tables it cleans (checked by auditTables())
            $policies = $pruner->getPolicies($entities);
            $tables = $this->auditTables($provider, $pruner, $entities, $policies);
        } catch (InvalidArgumentException $invalidArgumentException) {
            foreach (explode("\n", $invalidArgumentException->getMessage()) as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        if ($policiesOnly && !$cutoff instanceof \DateTimeImmutable) {
            // a table without policy is left alone, unless retention.default_max_age is set
            $tables = array_filter($tables, static fn (array $table): bool => $table['policy'] instanceof RetentionPolicy);
            if ([] === $tables) {
                $this->info('No model has a retention policy, and retention.default_max_age is not set. Nothing to clean.');

                return self::SUCCESS;
            }
        }

        $applied = array_filter(
            $policies,
            static fn (string $entity): bool => array_any($tables, static fn (array $table): bool => \in_array($entity, $table['models'], true)),
            ARRAY_FILTER_USE_KEY,
        );
        if ([] !== $applied) {
            $this->warn('Retention policies of the models (they override the global cutoff, "keep" or --date):');
            $this->table(['Model', 'Max age', 'Max entries'], \array_map(
                static fn (string $entity, RetentionPolicy $policy): array => [$entity, $policy->maxAge ?? '-', $policy->maxEntries ?? '-'],
                array_keys($applied),
                $applied,
            ));
        }

        $dryRun = true === $this->option('dry-run');
        $summary = \sprintf(
            '%s %d audit table%s: entries created before %s%s.',
            $dryRun ? 'Dry run on' : 'Cleaning',
            \count($tables),
            1 === \count($tables) ? '' : 's',
            $cutoff instanceof \DateTimeImmutable ? $cutoff->format(RetentionPruner::DATE_FORMAT) : 'their own cutoff',
            [] === $applied ? '' : ', or by their retention policy',
        );

        if (!$dryRun && !$this->confirmToProceed($summary)) {
            return self::FAILURE;
        }

        $this->info($summary);

        $statements = [];
        $failures = [];
        foreach ($tables as $table) {
            // a table that cannot be cleaned (a chained table being adopted, say) does not stop the others
            try {
                try {
                    array_push($statements, ...$pruner->pruneEntity($table['models'][0], $table['policy'], $cutoff, $dryRun));
                } catch (CheckpointDispatchException $checkpointDispatchException) {
                    // deleted all the same: only the publication of the prune checkpoint failed
                    array_push($statements, ...$checkpointDispatchException->statements);
                    $failures[] = \sprintf('The audit entries of %s (%s) were cleaned, but their prune checkpoint was not published: %s', $table['table'], implode(', ', $table['models']), $checkpointDispatchException->getMessage());
                }

                array_push($statements, ...$this->pruneRootIndex($provider, $table['models'][0], $table['table'], $dryRun));
            } catch (\Throwable $throwable) {
                $failures[] = \sprintf('The audit entries of %s (%s) could not be cleaned: %s', $table['table'], implode(', ', $table['models']), $throwable->getMessage());
                $this->line(\sprintf('  <error>✗</error> %s (%s)', $table['table'], implode(', ', $table['models'])));

                continue;
            }

            $this->line(\sprintf('  <info>✓</info> %s (%s)', $table['table'], implode(', ', $table['models'])));
        }

        if (true === $this->option('dump-sql')) {
            $this->newLine();
            $this->line($dryRun ? 'SQL statements to run:' : 'SQL statements run:');
            foreach ($statements as $statement) {
                $this->line($statement);
            }
        }

        if ([] !== $failures) {
            foreach ($failures as $failure) {
                $this->error($failure);
            }

            return self::FAILURE;
        }

        $this->info($dryRun ? 'Dry run: nothing was deleted.' : 'Audit entries cleaned.');

        return self::SUCCESS;
    }

    /**
     * The global cutoff: --date, or now minus the "keep" duration; false (after printing the error) when invalid.
     */
    private function cutoff(RetentionPruner $pruner): \DateTimeImmutable|false
    {
        $date = $this->option('date');
        if (null !== $date) {
            // taken first, so that "now" is not in the past
            $now = $pruner->now();

            try {
                // read in the timezone the entries are written in
                $cutoff = \is_string($date) && '' !== $date ? new \DateTimeImmutable($date, $pruner->getTimezone()) : null;
            } catch (\Exception) {
                $cutoff = null;
            }

            if (!$cutoff instanceof \DateTimeImmutable) {
                $this->error(\sprintf('Invalid date: "%s".', \is_string($date) ? $date : get_debug_type($date)));

                return false;
            }

            // "now", "tomorrow" or a typo in the year would delete every entry
            if ($cutoff >= $now) {
                $this->error(\sprintf('The --date must be in the past: "%s" is %s.', $date, $cutoff->format(RetentionPruner::DATE_FORMAT)));

                return false;
            }

            // printed in that timezone too, whatever offset the date carries
            return $cutoff->setTimezone($pruner->getTimezone());
        }

        $keep = $this->argument('keep') ?? self::DEFAULT_KEEP;
        $policy = \is_string($keep) ? $this->policy($keep) : null;
        if (!$policy instanceof RetentionPolicy) {
            $this->error(\sprintf('The "keep" argument must be an ISO 8601 duration greater than zero, such as P12M or P7D; "%s" given.', \is_string($keep) ? $keep : get_debug_type($keep)));

            return false;
        }

        $cutoff = $policy->getCutoff($pruner->now());
        \assert($cutoff instanceof \DateTimeImmutable);

        return $cutoff;
    }

    /**
     * The cutoff of the models without "max_age" when only the policies apply: retention.default_max_age, or null.
     */
    private function defaultCutoff(RetentionPruner $pruner): ?\DateTimeImmutable
    {
        $defaultMaxAge = AuditorServiceProvider::retentionOptions($this->laravel->make('config')->get('auditor.retention'))['default_max_age'];

        return null === $defaultMaxAge ? null : new RetentionPolicy($defaultMaxAge)->getCutoff($pruner->now());
    }

    /**
     * The models to clean, or null (after printing the error) when an --include or --exclude model has no audit table.
     *
     * @return null|list<string>
     */
    private function entities(EloquentProvider $provider, RetentionPruner $pruner): ?array
    {
        $names = static fn (mixed $value): array => array_values(\array_map(
            static fn (string $entity): string => mb_ltrim($entity, '\\'),
            array_filter((array) $value, \is_string(...)),
        ));
        $include = $names($this->option('include'));
        $exclude = $names($this->option('exclude'));
        $auditable = $pruner->getAuditableEntities();

        foreach ([...$include, ...$exclude] as $entity) {
            if (!\in_array($entity, $auditable, true)) {
                $this->error(\sprintf($provider->isAuditable($entity) ? 'Entity "%s" has no audit table.' : 'Entity "%s" is not configured for auditing.', $entity));

                return null;
            }
        }

        return array_values(array_filter(
            $auditable,
            static fn (string $entity): bool => ([] === $include || \in_array($entity, $include, true)) && !\in_array($entity, $exclude, true),
        ));
    }

    /**
     * The audit tables of the models to clean. Models that share a database table share an audit table, which the
     * RetentionPruner cleans as a whole: it is cleaned once, with the policy of its models that have one. The selection
     * must not split the models of a table, nor these models have different policies.
     *
     * @param list<string>                   $entities
     * @param array<string, RetentionPolicy> $policies
     *
     * @return array<string, array{table: string, models: non-empty-list<string>, policy: null|RetentionPolicy}> by connection and audit table
     *
     * @throws InvalidArgumentException when the selection splits the models of a table, or they have different policies
     */
    private function auditTables(EloquentProvider $provider, RetentionPruner $pruner, array $entities, array $policies): array
    {
        $schemaManager = new SchemaManager($provider);

        // every audited model, by connection and audit table
        $tables = [];
        foreach ($pruner->getAuditableEntities() as $entity) {
            $auditTable = $schemaManager->getAuditTableName($entity);
            $tableKey = $provider->getStorageServiceForEntity($entity)->getConnection()->getName().'.'.$auditTable;
            $tables[$tableKey] ??= ['table' => $auditTable, 'models' => [], 'policy' => null];
            $tables[$tableKey]['models'][] = $entity;
        }

        $now = $pruner->now();
        $errors = [];
        foreach ($tables as $tableKey => $table) {
            $selected = array_values(array_intersect($table['models'], $entities));
            if ([] === $selected) {
                unset($tables[$tableKey]);

                continue;
            }

            if ($selected !== $table['models']) {
                $errors[] = \sprintf('Models %s share the audit table "%s", which is cleaned as a whole: select all of them or none (--include, --exclude).', implode(', ', $table['models']), $table['table']);
            }

            // the same policy, whatever its spelling (P1Y, P12M)
            $owners = array_values(array_filter($table['models'], static fn (string $model): bool => isset($policies[$model])));
            $distinct = array_unique(\array_map(static fn (string $model): string => $policies[$model]->getCutoff($now)?->format('U.u').'|'.$policies[$model]->maxEntries, $owners));
            if (1 < \count($distinct)) {
                $errors[] = \sprintf('Models %s share the audit table "%s" but have different retention policies: give them the same one.', implode(', ', $owners), $table['table']);
            }

            $tables[$tableKey]['policy'] = [] === $owners ? null : $policies[$owners[0]];
        }

        if ([] !== $errors) {
            throw new InvalidArgumentException(implode("\n", $errors));
        }

        /** @var array<string, array{table: string, models: non-empty-list<string>, policy: null|RetentionPolicy}> $tables */
        return $tables;
    }

    /**
     * Deletes the rows of the audit root index whose entry is gone when no model has roots any more: the
     * RetentionPruner only does it while a model has roots, and audit:roots:rebuild never deletes a row. Skipped when
     * the index has no row of the table, the usual case, so that the scheduled runs do not query it for nothing.
     *
     * @return list<string> the DELETE statement, parameters inlined, or none
     */
    private function pruneRootIndex(EloquentProvider $provider, string $entity, string $auditTable, bool $dryRun): array
    {
        $configuration = $provider->getConfiguration();
        \assert($configuration instanceof Configuration);
        $connection = $provider->getStorageServiceForEntity($entity)->getConnection();
        $indexTable = $configuration->getRootIndexTableName();
        if ($configuration->hasRoots() || !$connection->getSchemaBuilder()->hasTable($indexTable)
            || !$connection->table($indexTable)->where('audit_table', '=', $auditTable)->exists()) {
            return [];
        }

        $query = $connection->table($indexTable)
            ->where('audit_table', '=', $auditTable)
            ->whereNotExists(static fn (Builder $entries): Builder => $entries
                ->selectRaw('1')
                ->from($auditTable)
                ->whereColumn($auditTable.'.object_id', '=', $indexTable.'.object_id')
                ->whereColumn($auditTable.'.transaction_id', '=', $indexTable.'.transaction_id'))
        ;
        $grammar = $query->getGrammar();
        $sql = $grammar->substituteBindingsIntoRawSql(
            $grammar->compileDelete($query),
            $connection->prepareBindings($grammar->prepareBindingsForDelete($query->getRawBindings())),
        );

        if (!$dryRun) {
            $query->delete();
        }

        return [$sql];
    }

    private function policy(string $duration): ?RetentionPolicy
    {
        try {
            return new RetentionPolicy($duration);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
