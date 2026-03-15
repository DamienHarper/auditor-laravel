<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Console;

use DH\AuditorLaravel\Console\CleanAuditLogsCommand;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(CleanAuditLogsCommand::class)]
final class CleanAuditLogsCommandTest extends TestCase
{
    protected function tearDown(): void
    {
        DB::connection('testing')->getSchemaBuilder()->dropIfExists('posts_audit');
        parent::tearDown();
    }

    public function testCommandWarnsWhenNoEntitiesConfigured(): void
    {
        $this->app['config']->set('auditor.entities', []);

        $this->artisan('audit:clean')
            ->expectsOutput('No entities configured. Nothing to clean.')
            ->assertExitCode(0)
        ;
    }

    public function testCommandFailsWhenKeepDaysIsZero(): void
    {
        $this->artisan('audit:clean', ['--keep-days' => 0])
            ->assertExitCode(1)
        ;
    }

    public function testCommandFailsForUnknownEntity(): void
    {
        $this->app['config']->set('auditor.entities', []);

        $this->artisan('audit:clean', ['--entity' => 'App\Models\NonExistent'])
            ->assertExitCode(1)
        ;
    }
}
