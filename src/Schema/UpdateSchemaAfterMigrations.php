<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Schema;

use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Service\AuditingService;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Database\Migrations\Migrator;

/**
 * Creates or updates the audit tables once "php artisan migrate" has run, also when no migration was pending (a model
 * newly audited): the audit tables follow the configuration of the models, not the migrations.
 *
 * Nothing happens on a rollback, with --pretend, nor when the migrations ran on another connection than the one the
 * audited models use (a tenant database, "--database=…").
 */
final class UpdateSchemaAfterMigrations
{
    private bool $pretending = false;

    public function __construct(private readonly Container $container) {}

    /**
     * NoPendingMigrations does not carry the options of the command: read --pretend from its input.
     */
    public function onCommandStarting(CommandStarting $event): void
    {
        $this->pretending = str_starts_with($event->command, 'migrate')
            && $event->input->hasParameterOption('--pretend', true);
    }

    public function onCommandFinished(): void
    {
        $this->pretending = false;
    }

    public function onMigrations(MigrationsEnded|NoPendingMigrations $event): void
    {
        if ('up' !== $event->method || $this->pretending) {
            return;
        }

        if ($event instanceof MigrationsEnded && true === ($event->options['pretend'] ?? false)) {
            return;
        }

        if (!$this->migratedTheAuditedConnection()) {
            return;
        }

        $this->container->make(SchemaManager::class)->updateAuditSchema();
    }

    private function migratedTheAuditedConnection(): bool
    {
        $provider = $this->container->make(EloquentProvider::class);
        $migrator = $this->container->make('migrator');
        \assert($migrator instanceof Migrator);

        // During "migrate", the default connection is the migrated one
        $migrated = $migrator->getConnection() ?? $this->container->make('db')->getDefaultConnection();

        foreach ($provider->getAuditingServices() as $service) {
            if ($service instanceof AuditingService && $service->getConnection()->getName() === $migrated) {
                return true;
            }
        }

        return false;
    }
}
