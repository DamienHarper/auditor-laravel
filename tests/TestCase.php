<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests;

use DH\AuditorLaravel\AuditorServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

use function Orchestra\Testbench\default_skeleton_path;

abstract class TestCase extends OrchestraTestCase
{
    protected function setUp(): void
    {
        // A cache of discovered models left by an interrupted run would change the entities of every test
        $cache = default_skeleton_path('bootstrap/cache/auditor.php');
        if (\is_string($cache) && is_file($cache)) {
            unlink($cache);
        }
        parent::setUp();
    }

    protected function getPackageProviders($app): array
    {
        return [AuditorServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        // Use SQLite in-memory for tests
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('auditor.connection', 'testing');
        $app['config']->set('auditor.storage_connection', 'testing');
    }

    protected function createPostTable(): void
    {
        DB::connection('testing')->getSchemaBuilder()->create('posts', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->text('body')->nullable();
            $table->timestamps();
        });
    }

    protected function dropPostTable(): void
    {
        DB::connection('testing')->getSchemaBuilder()->dropIfExists('posts');
    }
}
