<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'auditor:install
                            {--force : Overwrite the published configuration}';

    protected $description = 'Publish the auditor configuration and the assets of the audit viewer.';

    public function handle(): int
    {
        $this->call('vendor:publish', [
            '--tag' => 'auditor-config',
            '--force' => (bool) $this->option('force'),
        ]);
        // the CSS and JavaScript of the viewer follow the package: always replaced
        $this->call('vendor:publish', [
            '--tag' => 'auditor-assets',
            '--force' => true,
        ]);

        $this->components->info('auditor is installed.');
        $this->components->bulletList([
            'Mark your models with #[DH\Auditor\Attribute\Auditable] (models under app/Models are discovered).',
            'Run "php artisan migrate": the audit tables are created after the migrations.',
            'Set AUDITOR_VIEWER_ENABLED=true to browse the audit logs under /audit, and define the "viewAudit" gate to restrict it.',
        ]);

        return self::SUCCESS;
    }
}
