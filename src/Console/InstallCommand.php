<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'auditor:install
                            {--force : Overwrite the published configuration}';

    protected $description = 'Publish the auditor configuration.';

    public function handle(): int
    {
        $this->call('vendor:publish', [
            '--tag' => 'auditor-config',
            '--force' => (bool) $this->option('force'),
        ]);

        $this->components->info('auditor is installed.');
        $this->components->bulletList([
            'Mark your models with #[DH\Auditor\Attribute\Auditable] (models under app/Models are discovered).',
            'Run "php artisan migrate": the audit tables are created after the migrations.',
        ]);

        return self::SUCCESS;
    }
}
