<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\AuditorLaravel\Viewer\ActivityGraphProvider;
use Illuminate\Console\Command;

/**
 * audit:cache:clear, as auditor-bundle's command: clears the activity graph and the counts the viewer keeps in the
 * cache.
 */
final class ClearActivityCacheCommand extends Command
{
    protected $signature = 'audit:cache:clear
                            {--entity= : Clear the cache of one model only (FQCN)}';

    protected $description = 'Clear the activity graph cache of the audit viewer.';

    protected $help = <<<'HELP'
        The <info>%command.name%</info> command clears the activity graph and the action counts that the
        audit viewer keeps in the cache ("viewer.activity_graph.cache" option).

          <info>php artisan %command.name%</info>
          <info>php artisan %command.name% --entity='App\Models\Post'</info>

        Clearing the whole cache needs a cache store that supports tags (redis, memcached, array…); with
        another store, clear the cache of a model with --entity, or wait for the entries to expire.
        HELP;

    public function handle(): int
    {
        $provider = $this->laravel->make(ActivityGraphProvider::class);
        if (!$provider instanceof ActivityGraphProvider) {
            $this->components->warn('The activity graph is disabled.');

            return self::SUCCESS;
        }

        if (!$provider->isCacheAvailable()) {
            $this->components->warn('The activity graph cache is disabled.');

            return self::SUCCESS;
        }

        $entity = $this->option('entity');
        $entity = \is_string($entity) && '' !== $entity ? mb_ltrim($entity, '\\') : null;

        if ($provider->clearCache($entity)) {
            $this->components->info(null === $entity ? 'The activity graph cache is cleared.' : \sprintf('The activity graph cache of %s is cleared.', $entity));

            return self::SUCCESS;
        }

        if (null === $entity) {
            $this->components->warn('The cache store does not support tags: clear the cache of a model with --entity.');
        } else {
            $this->components->warn(\sprintf('Could not clear the activity graph cache of %s.', $entity));
        }

        return self::SUCCESS;
    }
}
