<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\Auditor\Provider\Eloquent\Auditing\Snapshot\Snapshotter;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Database\Eloquent\Model;

/**
 * audit:snapshot, the Artisan command of the Snapshotter of the Eloquent provider, as the Doctrine provider's
 * SnapshotCommand.
 */
final class SnapshotCommand extends Command implements Isolatable
{
    protected $signature = 'audit:snapshot
                            {models?* : Audited models to snapshot (FQCN)}
                            {--a|all : Snapshot every audited model}
                            {--b|batch-size=500 : Number of models read and written per database transaction}
                            {--f|force : Also snapshot the models that already have an audit history}
                            {--dry-run : Count the models to snapshot without writing anything}';

    protected $description = 'Record the current state of existing models in their audit tables.';

    protected $help = <<<'HELP'
        The <info>%command.name%</info> command writes one entry per existing model in its audit table: an
        "insert" entry flagged as a snapshot, that holds the current value of every audited attribute. Use it
        once auditing is enabled on a database that already holds data.

          <info>php artisan %command.name% 'App\Models\Post' 'App\Models\Comment'</info>
          <info>php artisan %command.name% --all --batch-size=1000</info>

        Models that already have an audit history are skipped, so the command can be run again safely;
        <info>--force</info> snapshots them anyway (a manual snapshot of the current state). The rows are read
        without the global scopes of the model: soft deleted rows are snapshotted too. Models that share an
        audit table are snapshotted once, as the first of them. With --isolated, a run started while another
        one runs does nothing.
        HELP;

    public function handle(EloquentProvider $provider): int
    {
        $requested = array_values(array_unique(\array_map(
            static fn (string $model): string => mb_ltrim($model, '\\'),
            array_filter((array) $this->argument('models'), \is_string(...)),
        )));
        $all = true === $this->option('all');
        $force = true === $this->option('force');
        $dryRun = true === $this->option('dry-run');
        $batchSize = filter_var($this->option('batch-size'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if (false === $batchSize) {
            $this->error('The "--batch-size" option must be a positive integer.');

            return self::FAILURE;
        }

        if ($all === ([] !== $requested)) {
            $this->error('Give the models to snapshot, or the --all option.');

            return self::FAILURE;
        }

        $models = $this->models($provider, $all ? null : $requested, $force);
        if (null === $models) {
            return self::FAILURE;
        }

        if ([] === $models) {
            $this->warn('No model is audited. Nothing to snapshot.');

            return self::SUCCESS;
        }

        $snapshotter = new Snapshotter($provider);
        $rows = [];
        foreach ($models as $model) {
            $this->line(\sprintf('<comment>%s</comment>', $model));
            $progressBar = $this->output->createProgressBar($snapshotter->count($model));
            $result = $snapshotter->snapshot(
                $model,
                $batchSize,
                $force,
                $dryRun,
                static function (int $read) use ($progressBar): void {
                    $progressBar->advance($read);
                },
            );
            $progressBar->finish();
            $this->newLine(2);
            $rows[] = [$model, $result->read, $result->snapshotted, $result->skipped()];
        }

        $this->table(['Model', 'Read', $dryRun ? 'To snapshot' : 'Snapshotted', 'Skipped (with a history)'], $rows);
        $this->info($dryRun ? 'Dry run: nothing was written.' : 'Snapshot done.');

        return self::SUCCESS;
    }

    /**
     * The models to snapshot, one per table and audit table, or null (after printing the error) when a model named cannot be
     * snapshotted.
     *
     * @param null|list<string> $requested null for every audited model
     * @param bool              $force     whether the models with a history are snapshotted too
     *
     * @return null|list<string>
     */
    private function models(EloquentProvider $provider, ?array $requested, bool $force): ?array
    {
        foreach ($requested ?? [] as $model) {
            // an audited model has an audit table: "skip_disabled_entities" only skips the disabled ones
            if (!$provider->isAudited($model)) {
                $this->error(\sprintf('Model "%s" is not audited (unknown model or auditing disabled).', $model));

                return null;
            }
        }

        $schemaManager = new SchemaManager($provider);
        $byTable = [];
        foreach ($requested ?? array_filter(\array_map(\strval(...), array_keys($provider->getConfiguration()->getEntities())), $provider->isAudited(...)) as $model) {
            // the same rows (connection and table of the model) written to the same audit table
            $source = new $model();
            \assert($source instanceof Model);
            $auditTable = $provider->getStorageServiceForEntity($model)->getConnection()->getName().'.'.$schemaManager->getAuditTableName($model);
            $byTable[$auditTable][$source->getConnection()->getName().'.'.$source->getTable()][] = $model;
        }

        $models = [];
        foreach ($byTable as $sources) {
            $first = [];
            foreach ($sources as $tableModels) {
                // the rows of the table would be read, and with --force written, once per model
                if (1 < \count($tableModels)) {
                    $this->warn(\sprintf('Models %s share a table and its audit table: their rows are snapshotted once, as %s.', implode(', ', $tableModels), $tableModels[0]));
                }

                $first[] = $tableModels[0];
            }

            // the history of a row is found by its key in the audit table, whatever the table the row comes from
            if (1 < \count($first) && !$force) {
                $this->error(\sprintf('Models %s write the rows of different tables to the same audit table: a row would be taken for one with a history when another table has a row with the same key. Use --force to snapshot all their rows.', implode(', ', $first)));

                return null;
            }

            array_push($models, ...$first);
        }

        return $models;
    }
}
