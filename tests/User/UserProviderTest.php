<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\User;

use DH\Auditor\User\UserInterface;
use DH\Auditor\User\UserInterface as AuditorUserInterface;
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
        $authUser = $this->createAuthenticatableMock('42');
        Auth::shouldReceive('user')->andReturn($authUser);

        $user = ($this->provider)();

        $this->assertInstanceOf(AuditorUserInterface::class, $user);
        $this->assertSame('42', $user->identifier);
        // No email property on mock → username falls back to identifier
        $this->assertSame('42', $user->username);
    }

    public function testReturnsNullWhenUserHasNoIdentifier(): void
    {
        $authUser = $this->createMock(Authenticatable::class);
        $authUser->method('getAuthIdentifier')->willReturn(null);

        Auth::shouldReceive('user')->andReturn($authUser);

        $this->assertNotInstanceOf(UserInterface::class, ($this->provider)());
    }

    /**
     * Creates a mock Authenticatable with getAuthIdentifier().
     */
    private function createAuthenticatableMock(string $id): Authenticatable
    {
        $mock = $this->createMock(Authenticatable::class);
        $mock->method('getAuthIdentifier')->willReturn($id);

        return $mock;
    }
}
