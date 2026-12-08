<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Discovery\ModelDiscovery;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

class CacheModelsCommand extends Command
{
    protected $signature = 'auditor:cache';

    protected $description = 'Cache the list of the Eloquent models discovered with #[Auditable].';

    public function handle(ModelDiscovery $discovery, Filesystem $files): int
    {
        $path = AuditorServiceProvider::discoveredModelsCachePath($this->laravel);
        $models = $discovery->discover((array) config('auditor.discover', []));

        $files->ensureDirectoryExists(\dirname($path));
        $files->put($path, '<?php return '.var_export($models, true).';'.PHP_EOL);

        $this->components->info(\sprintf('%d auditable model%s cached.', \count($models), 1 === \count($models) ? '' : 's'));

        return self::SUCCESS;
    }
}
