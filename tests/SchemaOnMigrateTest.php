<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests;

use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Schema\UpdateSchemaAfterMigrations;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\Nested\AuditedComment;
use Illuminate\Database\Schema\Builder;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * "php artisan migrate" creates the audit tables of the models, discovered ones included.
 *
 * @internal
 */
#[CoversClass(AuditorServiceProvider::class)]
#[CoversClass(UpdateSchemaAfterMigrations::class)]
final class SchemaOnMigrateTest extends TestCase
{
    // The command events (CommandStarting) are only dispatched in tests with this trait, as in a real "artisan" run
    use WithConsoleEvents;

    private const string MIGRATIONS = __DIR__.'/Fixtures/migrations';

    public function testMigrateCreatesTheAuditTables(): void
    {
        $this->migrate();

        $this->assertTrue($this->schema()->hasTable('comments_audit'));

        // The discovered model is audited
        AuditedComment::create(['body' => 'First']);
        $entries = $this->app->make(Reader::class)->createQuery(AuditedComment::class)->execute();
        $this->assertCount(1, $entries);
    }

    public function testMigrateWithoutPendingMigrationUpdatesTheAuditTables(): void
    {
        $this->migrate();
        $this->schema()->drop('comments_audit');

        $this->migrate();

        $this->assertTrue($this->schema()->hasTable('comments_audit'));
    }

    public function testRollbackLeavesTheAuditTables(): void
    {
        $this->migrate();
        $this->schema()->drop('comments_audit');

        $this->artisan('migrate:rollback', ['--path' => self::MIGRATIONS, '--realpath' => true])->assertExitCode(0);

        $this->assertFalse($this->schema()->hasTable('comments_audit'));
    }

    public function testPretendChangesNothing(): void
    {
        $this->artisan('migrate', ['--path' => self::MIGRATIONS, '--realpath' => true, '--pretend' => true])->assertExitCode(0);

        $this->assertFalse($this->schema()->hasTable('comments_audit'));
    }

    public function testPretendWithoutPendingMigrationChangesNothing(): void
    {
        $this->migrate();
        $this->schema()->drop('comments_audit');

        $this->artisan('migrate', ['--path' => self::MIGRATIONS, '--realpath' => true, '--pretend' => true])->assertExitCode(0);

        $this->assertFalse($this->schema()->hasTable('comments_audit'));

        // Migrations run afterwards, without a command, are not a dry run
        $this->app->make('migrator')->run([self::MIGRATIONS]);
        $this->assertTrue($this->schema()->hasTable('comments_audit'));
    }

    public function testMigrationsOfAnotherConnectionLeaveTheAuditTables(): void
    {
        $this->app->make('config')->set('database.connections.tenant', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        $this->artisan('migrate', ['--path' => self::MIGRATIONS, '--realpath' => true, '--database' => 'tenant'])->assertExitCode(0);

        $this->assertTrue(DB::connection('tenant')->getSchemaBuilder()->hasTable('comments'));
        $this->assertFalse($this->schema()->hasTable('comments_audit'));
        $this->assertFalse(DB::connection('tenant')->getSchemaBuilder()->hasTable('comments_audit'));
    }

    #[DefineEnvironment('turnOffTheSchemaUpdate')]
    public function testSchemaUpdateCanBeTurnedOff(): void
    {
        $this->migrate();

        $this->assertTrue($this->schema()->hasTable('comments'));
        $this->assertFalse($this->schema()->hasTable('comments_audit'));
    }

    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('auditor.discover', [__DIR__.'/Fixtures/Discovery/Nested']);
    }

    protected function turnOffTheSchemaUpdate(Application $app): void
    {
        // A value read from the environment
        $app['config']->set('auditor.update_schema_on_migrate', 'false');
    }

    private function migrate(): void
    {
        $this->artisan('migrate', ['--path' => self::MIGRATIONS, '--realpath' => true])->assertExitCode(0);
    }

    private function schema(): Builder
    {
        return DB::connection('testing')->getSchemaBuilder();
    }
}
