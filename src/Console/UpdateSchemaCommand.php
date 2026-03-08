<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use Illuminate\Console\Command;

class UpdateSchemaCommand extends Command
{
    protected $signature = 'audit:schema:update';

    protected $description = 'Create or update audit tables for all configured entities.';

    public function handle(EloquentProvider $provider): int
    {
        $manager = new SchemaManager($provider);

        $entities = $provider->getConfiguration()->getEntities();

        if ([] === $entities) {
            $this->warn('No entities configured. Nothing to do.');

            return self::SUCCESS;
        }

        $this->info('Updating audit schema…');

        $manager->updateAuditSchema();

        foreach (array_keys($entities) as $entity) {
            $auditTable = $entities[$entity]['computed_audit_table_name'] ?? '(unknown)';
            $this->line(\sprintf('  <info>✓</info> %s → <comment>%s</comment>', $entity, $auditTable));
        }

        $this->info('Audit schema updated successfully.');

        return self::SUCCESS;
    }
}
