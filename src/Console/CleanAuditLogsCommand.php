<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\Auditor\Provider\Eloquent\EloquentProvider;
use Illuminate\Console\Command;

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

        if ($keepDays < 1) {
            $this->error('--keep-days must be a positive integer.');

            return self::FAILURE;
        }

        $cutoff = new \DateTimeImmutable()->modify(\sprintf('-%d days', $keepDays));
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
        }

        $this->info(\sprintf('Done. %d audit entr%s deleted in total.', $totalDeleted, 1 !== $totalDeleted ? 'ies' : 'y'));

        return self::SUCCESS;
    }
}
