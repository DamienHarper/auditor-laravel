<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Mcp;

use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\User;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The audited models of the MCP tests: posts, which only the users granted the "auditor" ability can read, and users,
 * whose email is redacted by the MCP options.
 */
trait McpTestTrait
{
    protected function setUpMcpModels(): void
    {
        $this->createPostTable();
        DB::connection('testing')->getSchemaBuilder()->create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->timestamps();
        });
        $this->artisan('audit:schema:update')->assertExitCode(0);

        Gate::define('auditor', static fn (User $user): bool => 'alice@example.com' === $user->email);
        Auth::viaRequest('header', static fn (): null => null);
        Auth::provider('broken', static fn (): EloquentUserProvider => new class(new BcryptHasher(), User::class) extends EloquentUserProvider {
            public function retrieveById($identifier): never
            {
                throw new QueryException('testing', 'select * from "users" where "id" = ?', [$identifier], new \PDOException('invalid input syntax for type bigint'));
            }
        });
    }

    protected function tearDownMcpModels(): void
    {
        $schema = DB::connection('testing')->getSchemaBuilder();
        foreach (['posts_audit', 'users_audit', 'users'] as $table) {
            $schema->dropIfExists($table);
        }

        $this->dropPostTable();
    }

    protected function enableTheMcpServer(Application $app): void
    {
        $app['config']->set('auth.providers.users.model', User::class);
        // a guard that is not the default one, and one without user provider
        $app['config']->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('auth.guards.header', ['driver' => 'header']);
        // a user provider whose database refuses the identifier
        $app['config']->set('auth.guards.broken', ['driver' => 'session', 'provider' => 'broken']);
        $app['config']->set('auth.providers.broken', ['driver' => 'broken']);
        $app['config']->set('auditor.entities', [Post::class => ['roles' => ['view' => ['auditor']]], User::class => []]);
        $app['config']->set('auditor.mcp', ['enabled' => true, 'redacted_fields' => ['email'], 'http' => ['enabled' => true, 'middleware' => ['api'], 'guard' => null]]);
    }
}
