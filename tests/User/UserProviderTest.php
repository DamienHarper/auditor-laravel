<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\User;

use DH\Auditor\User\UserInterface as AuditorUserInterface;
use DH\AuditorLaravel\Tests\TestCase;
use DH\AuditorLaravel\User\UserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;

/**
 * @internal
 *
 * @covers \DH\AuditorLaravel\User\UserProvider
 */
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

        self::assertNull(($this->provider)());
    }

    public function testReturnsAuditorUserWhenAuthenticated(): void
    {
        $authUser = $this->createAuthenticatableMock('42');
        Auth::shouldReceive('user')->andReturn($authUser);

        $user = ($this->provider)();

        self::assertInstanceOf(AuditorUserInterface::class, $user);
        self::assertSame('42', $user->identifier);
        // No email property on mock → username falls back to identifier
        self::assertSame('42', $user->username);
    }

    public function testReturnsNullWhenUserHasNoIdentifier(): void
    {
        $authUser = $this->getMockBuilder(Authenticatable::class)->getMock();
        $authUser->method('getAuthIdentifier')->willReturn(null);

        Auth::shouldReceive('user')->andReturn($authUser);

        self::assertNull(($this->provider)());
    }

    /**
     * Creates a mock Authenticatable with getAuthIdentifier().
     */
    private function createAuthenticatableMock(string $id): Authenticatable
    {
        $mock = $this->getMockBuilder(Authenticatable::class)->getMock();
        $mock->method('getAuthIdentifier')->willReturn($id);

        return $mock;
    }
}
