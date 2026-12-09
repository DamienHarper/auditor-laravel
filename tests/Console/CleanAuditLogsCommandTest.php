<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Console;

use DH\AuditorLaravel\Console\CleanAuditLogsCommand;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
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
        $this->dropPostTable();
        parent::tearDown();
    }

    #[DefineEnvironment('auditPostsInKiritimati')]
    public function testTheCutoffIsInTheAuditorTimezone(): void
    {
        $this->createPostTable();
        $this->artisan('audit:schema:update')->assertExitCode(0);
        $expired = Post::create(['title' => 'Expired']);
        $kept = Post::create(['title' => 'Kept']);

        // created_at is written in the auditor timezone (UTC+14), 14 hours ahead of the PHP default timezone (UTC)
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Pacific/Kiritimati'));
        $audits = DB::connection('testing')->table('posts_audit');
        (clone $audits)->where('object_id', (string) $expired->id)->update(['created_at' => $now->modify('-26 hours')->format('Y-m-d H:i:s')]);
        (clone $audits)->where('object_id', (string) $kept->id)->update(['created_at' => $now->modify('-22 hours')->format('Y-m-d H:i:s')]);

        $this->artisan('audit:clean', ['--keep-days' => 1])->assertExitCode(0);

        $this->assertSame([(string) $kept->id], $audits->pluck('object_id')->map(static fn (mixed $id): string => (string) $id)->all());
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

    protected function auditPostsInKiritimati(Application $app): void
    {
        $app['config']->set('app.timezone', 'UTC');
        $app['config']->set('auditor.timezone', 'Pacific/Kiritimati');
        $app['config']->set('auditor.entities', [Post::class => []]);
    }
}
