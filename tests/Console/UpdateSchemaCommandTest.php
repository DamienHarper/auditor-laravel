<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Console;

use DH\AuditorLaravel\Console\UpdateSchemaCommand;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(UpdateSchemaCommand::class)]
final class UpdateSchemaCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
    }

    protected function tearDown(): void
    {
        DB::connection('testing')->getSchemaBuilder()->dropIfExists('posts_audit');
        $this->dropPostTable();
        parent::tearDown();
    }

    public function testCommandCreatesAuditTable(): void
    {
        $this->app['config']->set('auditor.entities', [
            Post::class => ['enabled' => true],
        ]);

        // Reload bindings with new config
        $this->refreshApplication();
        $this->app['config']->set('database.default', 'testing');
        $this->app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $this->app['config']->set('auditor.connection', 'testing');
        $this->app['config']->set('auditor.storage_connection', 'testing');
        $this->app['config']->set('auditor.entities', [Post::class => ['enabled' => true]]);

        $this->createPostTable();

        $this->artisan('audit:schema:update')
            ->assertExitCode(0)
        ;
    }

    public function testCommandWarnsWhenNoEntitiesConfigured(): void
    {
        $this->app['config']->set('auditor.entities', []);

        $this->artisan('audit:schema:update')
            ->expectsOutput('No entities configured. Nothing to do.')
            ->assertExitCode(0)
        ;
    }
}
