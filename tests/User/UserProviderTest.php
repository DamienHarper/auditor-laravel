<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\User;

use DH\Auditor\User\UserInterface;
use DH\Auditor\User\UserInterface as AuditorUserInterface;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use DH\AuditorLaravel\User\UserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(UserProvider::class)]
final class UserProviderTest extends TestCase
{
    private UserProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = new UserProvider();
    }

    public function testReturnsNullWhenNotAuthenticated(): void
    {
        Auth::shouldReceive('user')->andReturn(null);

        $this->assertNotInstanceOf(UserInterface::class, ($this->provider)());
    }

    public function testReturnsAuditorUserWhenAuthenticated(): void
    {
        $authUser = $this->createAuthenticatableStub('42');
        Auth::shouldReceive('user')->andReturn($authUser);

        $user = ($this->provider)();

        $this->assertInstanceOf(AuditorUserInterface::class, $user);
        $this->assertSame('42', $user->identifier);
        // No email property on the stub → username falls back to identifier
        $this->assertSame('42', $user->username);
    }

    public function testPrefersTheEmailOfAnEloquentUser(): void
    {
        $authUser = new User(['email' => 'jane@example.com']);
        $authUser->id = 42;
        Auth::shouldReceive('user')->andReturn($authUser);

        $user = ($this->provider)();

        $this->assertInstanceOf(AuditorUserInterface::class, $user);
        $this->assertSame('42', $user->identifier);
        $this->assertSame('jane@example.com', $user->username);
        $this->assertSame(User::class, $user->fqdn);
    }

    public function testFallsBackToTheIdentifierWithoutEmail(): void
    {
        $authUser = new User();
        $authUser->id = 42;
        Auth::shouldReceive('user')->andReturn($authUser);

        $user = ($this->provider)();

        $this->assertInstanceOf(AuditorUserInterface::class, $user);
        $this->assertSame('42', $user->username);
    }

    public function testReturnsNullWhenUserHasNoIdentifier(): void
    {
        $authUser = $this->createStub(Authenticatable::class);
        $authUser->method('getAuthIdentifier')->willReturn(null);

        Auth::shouldReceive('user')->andReturn($authUser);

        $this->assertNotInstanceOf(UserInterface::class, ($this->provider)());
    }

    /**
     * Creates a stub Authenticatable with getAuthIdentifier().
     */
    private function createAuthenticatableStub(string $id): Authenticatable
    {
        $stub = $this->createStub(Authenticatable::class);
        $stub->method('getAuthIdentifier')->willReturn($id);

        return $stub;
    }
}
