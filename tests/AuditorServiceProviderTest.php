<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests;

use DH\Auditor\Auditor;
use DH\Auditor\Configuration as AuditorConfiguration;
use DH\Auditor\Provider\Eloquent\Configuration as EloquentProviderConfiguration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Security\RoleChecker;
use DH\AuditorLaravel\User\UserProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 */
#[CoversClass(AuditorServiceProvider::class)]
final class AuditorServiceProviderTest extends TestCase
{
    public function testAuditorIsBoundInContainer(): void
    {
        $this->assertTrue($this->app->bound(Auditor::class));
        $this->assertInstanceOf(Auditor::class, $this->app->make(Auditor::class));
    }

    public function testAuditorAliasIsBound(): void
    {
        $this->assertInstanceOf(Auditor::class, $this->app->make('auditor'));
    }

    public function testAuditorConfigurationIsBound(): void
    {
        $config = $this->app->make(AuditorConfiguration::class);
        $this->assertInstanceOf(AuditorConfiguration::class, $config);
    }

    public function testEloquentProviderIsBound(): void
    {
        $provider = $this->app->make(EloquentProvider::class);
        $this->assertInstanceOf(EloquentProvider::class, $provider);
    }

    public function testEloquentProviderConfigurationIsBound(): void
    {
        $config = $this->app->make(EloquentProviderConfiguration::class);
        $this->assertInstanceOf(EloquentProviderConfiguration::class, $config);
    }

    public function testReaderIsBound(): void
    {
        $reader = $this->app->make(Reader::class);
        $this->assertInstanceOf(Reader::class, $reader);
    }

    public function testSchemaManagerIsBound(): void
    {
        $manager = $this->app->make(SchemaManager::class);
        $this->assertInstanceOf(SchemaManager::class, $manager);
    }

    public function testUserProviderIsBound(): void
    {
        $provider = $this->app->make(UserProvider::class);
        $this->assertInstanceOf(UserProvider::class, $provider);
    }

    public function testRoleCheckerIsBound(): void
    {
        $checker = $this->app->make(RoleChecker::class);
        $this->assertInstanceOf(RoleChecker::class, $checker);
    }

    public function testSymfonyEventDispatcherIsBound(): void
    {
        $dispatcher = $this->app->make(EventDispatcher::class);
        $this->assertInstanceOf(EventDispatcher::class, $dispatcher);
    }

    public function testEloquentProviderIsRegisteredWithAuditor(): void
    {
        $auditor = $this->app->make(Auditor::class);
        $this->assertTrue($auditor->hasProvider(EloquentProvider::class));
    }

    public function testAuditorUsesSymfonyDispatcher(): void
    {
        $auditor = $this->app->make(Auditor::class);
        $this->assertInstanceOf(EventDispatcher::class, $auditor->getEventDispatcher());
    }

    public function testDefaultConfigValues(): void
    {
        $config = $this->app->make('config')->get('auditor');

        $this->assertTrue($config['enabled']);
        $this->assertSame('UTC', $config['timezone']);
        $this->assertSame('', $config['table_prefix']);
        $this->assertSame('_audit', $config['table_suffix']);
        $this->assertSame([], $config['ignored_columns']);
        $this->assertSame([], $config['entities']);
        $this->assertFalse($config['viewer']['enabled']);
    }

    public function testSymfonyDispatcherIsDistinctFromLaravelDispatcher(): void
    {
        $symfonyDispatcher = $this->app->make(EventDispatcher::class);
        $laravelDispatcher = $this->app->make('events');

        $this->assertNotSame($symfonyDispatcher, $laravelDispatcher);
    }

    public function testSingletonBinding(): void
    {
        $auditor1 = $this->app->make(Auditor::class);
        $auditor2 = $this->app->make(Auditor::class);

        $this->assertSame($auditor1, $auditor2);
    }

    public function testEloquentProviderImplementsResetInterface(): void
    {
        $provider = $this->app->make(EloquentProvider::class);
        $this->assertInstanceOf(ResetInterface::class, $provider);
    }

    public function testEloquentProviderResetDoesNotThrow(): void
    {
        // reset() must not throw and must leave the provider in a usable state
        $provider = $this->app->make(EloquentProvider::class);
        $provider->reset();

        // Provider is still functional after reset
        $this->assertInstanceOf(EloquentProvider::class, $provider);
    }
}
