<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\AuditorLaravel\AuditorServiceProvider;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

class ClearModelsCommand extends Command
{
    protected $signature = 'auditor:clear';

    protected $description = 'Remove the cached list of the auditable models.';

    public function handle(Filesystem $files): int
    {
        $files->delete(AuditorServiceProvider::discoveredModelsCachePath($this->laravel));

        $this->components->info('Cached auditable models cleared.');

        return self::SUCCESS;
    }
}
