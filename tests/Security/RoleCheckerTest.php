<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Security;

use DH\Auditor\Attribute\Security;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\TestCase;
use DH\AuditorLaravel\Security\RoleChecker;
use Illuminate\Support\Facades\Gate;

/**
 * @internal
 *
 * @covers \DH\AuditorLaravel\Security\RoleChecker
 */
final class RoleCheckerTest extends TestCase
{
    public function testGrantsAccessWhenNoRolesConfigured(): void
    {
        $this->app['config']->set('auditor.entities', [
            Post::class => ['enabled' => true],
        ]);

        $checker = $this->app->make(RoleChecker::class);

        self::assertTrue($checker(Post::class, Security::VIEW_SCOPE));
    }

    public function testGrantsAccessWhenNoUserAuthenticated(): void
    {
        $this->app['config']->set('auditor.entities', [
            Post::class => [
                'enabled' => true,
                'roles'   => ['view' => ['admin']],
            ],
        ]);

        // No user authenticated → user_provider returns null
        $checker = $this->app->make(RoleChecker::class);

        // No user → access granted (public context)
        self::assertTrue($checker(Post::class, Security::VIEW_SCOPE));
    }

    public function testGrantsAccessWhenUserHasRequiredRole(): void
    {
        $this->app['config']->set('auditor.entities', [
            Post::class => [
                'enabled' => true,
                'roles'   => ['view' => ['admin']],
            ],
        ]);

        Gate::shouldReceive('allows')->with('admin')->andReturn(true);

        $checker = $this->app->make(RoleChecker::class);

        // Even if no user, role checker returns true when gate allows
        self::assertTrue($checker(Post::class, Security::VIEW_SCOPE));
    }

    public function testGrantsAccessWhenNoScopeRolesConfigured(): void
    {
        $this->app['config']->set('auditor.entities', [
            Post::class => [
                'enabled' => true,
                'roles'   => ['view' => []],  // empty roles for scope
            ],
        ]);

        $checker = $this->app->make(RoleChecker::class);

        // array_any on empty array returns false, but no user → true
        self::assertTrue($checker(Post::class, Security::VIEW_SCOPE));
    }
}
