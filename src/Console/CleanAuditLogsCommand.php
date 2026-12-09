<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

class CleanAuditLogsCommand extends Command
{
    protected $signature = 'audit:clean
                            {--keep-days=90 : Number of days of audit logs to keep}
                            {--entity= : Only clean logs for this entity FQCN (optional)}';

    protected $description = 'Delete audit log entries older than a given number of days.';

    public function handle(EloquentProvider $provider): int
    {
        $keepDays = (int) $this->option('keep-days');
        $entity = $this->option('entity');
        $entity = \is_string($entity) ? mb_ltrim($entity, '\\') : null;

        if ($keepDays < 1) {
            $this->error('--keep-days must be a positive integer.');

            return self::FAILURE;
        }

        // created_at is written in the auditor timezone, which may differ from the application's
        $timezone = new \DateTimeZone($provider->getAuditor()->getConfiguration()->timezone);
        $cutoff = new \DateTimeImmutable('now', $timezone)->modify(\sprintf('-%d days', $keepDays));
        $cutoffString = $cutoff->format('Y-m-d H:i:s');

        // a model disabled by its configuration has no audit table with "skip_disabled_entities"
        $configured = $provider->getConfiguration()->getEntities();
        $entities = array_filter($configured, $provider->hasAuditTable(...), ARRAY_FILTER_USE_KEY);

        if (null !== $entity) {
            if (!\array_key_exists($entity, $entities)) {
                $this->error(\sprintf($provider->isAuditable($entity) ? 'Entity "%s" has no audit table.' : 'Entity "%s" is not configured for auditing.', $entity));

                return self::FAILURE;
            }

            $entities = [$entity => $entities[$entity]];
        }

        if ([] === $entities) {
            $this->warn([] === $configured ? 'No entities configured. Nothing to clean.' : 'Every configured entity is disabled and has no audit table (skip_disabled_entities). Nothing to clean.');

            return self::SUCCESS;
        }

        $this->info(\sprintf('Cleaning audit logs older than %d days (before %s)…', $keepDays, $cutoffString));

        $totalDeleted = 0;

        foreach ($entities as $entityClass => $entityConfig) {
            $auditTable = $entityConfig['computed_audit_table_name'] ?? null;
            if (null === $auditTable) {
                continue;
            }

            $storageService = $provider->getStorageServiceForEntity($entityClass);
            $connection = $storageService->getConnection();

            $deleted = $connection->table($auditTable)
                ->where('created_at', '<', $cutoffString)
                ->delete()
            ;

            $totalDeleted += $deleted;
            $this->line(\sprintf('  <info>✓</info> %s: <comment>%d</comment> entr%s deleted', $auditTable, $deleted, 1 !== $deleted ? 'ies' : 'y'));

            $pruned = 0 < $deleted ? $this->pruneRootIndex($provider, $connection, $auditTable) : 0;
            if (0 < $pruned) {
                $this->line(\sprintf('    <comment>%d</comment> audit root index row%s deleted', $pruned, 1 !== $pruned ? 's' : ''));
            }
        }

        $this->info(\sprintf('Done. %d audit entr%s deleted in total.', $totalDeleted, 1 !== $totalDeleted ? 'ies' : 'y'));

        return self::SUCCESS;
    }

    /**
     * Deletes the rows of the audit root index of the audit table whose entry is gone (rows written by hand included),
     * as the Doctrine provider's retention does: they would stay forever otherwise, audit:roots:rebuild never deletes
     * a row.
     */
    private function pruneRootIndex(EloquentProvider $provider, Connection $connection, string $auditTable): int
    {
        $configuration = $provider->getConfiguration();
        \assert($configuration instanceof Configuration);
        $indexTable = $configuration->getRootIndexTableName();
        // also when no model has roots any more; the rows of an audit table that is no longer audited are left
        if (!$connection->getSchemaBuilder()->hasTable($indexTable)) {
            return 0;
        }

        return $connection->table($indexTable)
            ->where('audit_table', $auditTable)
            ->whereNotExists(static fn (Builder $entries): Builder => $entries
                ->selectRaw('1')
                ->from($auditTable)
                ->whereColumn($auditTable.'.object_id', $indexTable.'.object_id')
                ->whereColumn($auditTable.'.transaction_id', $indexTable.'.transaction_id'))
            ->delete()
        ;
    }
}
