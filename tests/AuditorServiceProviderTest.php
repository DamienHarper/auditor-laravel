<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests;

use DH\Auditor\Auditor;
use DH\Auditor\Configuration as AuditorConfiguration;
use DH\Auditor\Provider\Eloquent\Configuration as EloquentProviderConfiguration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\AuditorLaravel\Security\RoleChecker;
use DH\AuditorLaravel\User\UserProvider;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 *
 * @covers \DH\AuditorLaravel\AuditorServiceProvider
 */
final class AuditorServiceProviderTest extends TestCase
{
    public function testAuditorIsBoundInContainer(): void
    {
        self::assertTrue($this->app->bound(Auditor::class));
        self::assertInstanceOf(Auditor::class, $this->app->make(Auditor::class));
    }

    public function testAuditorAliasIsBound(): void
    {
        self::assertInstanceOf(Auditor::class, $this->app->make('auditor'));
    }

    public function testAuditorConfigurationIsBound(): void
    {
        $config = $this->app->make(AuditorConfiguration::class);
        self::assertInstanceOf(AuditorConfiguration::class, $config);
    }

    public function testEloquentProviderIsBound(): void
    {
        $provider = $this->app->make(EloquentProvider::class);
        self::assertInstanceOf(EloquentProvider::class, $provider);
    }

    public function testEloquentProviderConfigurationIsBound(): void
    {
        $config = $this->app->make(EloquentProviderConfiguration::class);
        self::assertInstanceOf(EloquentProviderConfiguration::class, $config);
    }

    public function testReaderIsBound(): void
    {
        $reader = $this->app->make(Reader::class);
        self::assertInstanceOf(Reader::class, $reader);
    }

    public function testSchemaManagerIsBound(): void
    {
        $manager = $this->app->make(SchemaManager::class);
        self::assertInstanceOf(SchemaManager::class, $manager);
    }

    public function testUserProviderIsBound(): void
    {
        $provider = $this->app->make(UserProvider::class);
        self::assertInstanceOf(UserProvider::class, $provider);
    }

    public function testRoleCheckerIsBound(): void
    {
        $checker = $this->app->make(RoleChecker::class);
        self::assertInstanceOf(RoleChecker::class, $checker);
    }

    public function testSymfonyEventDispatcherIsBound(): void
    {
        $dispatcher = $this->app->make(EventDispatcher::class);
        self::assertInstanceOf(EventDispatcher::class, $dispatcher);
    }

    public function testEloquentProviderIsRegisteredWithAuditor(): void
    {
        $auditor = $this->app->make(Auditor::class);
        self::assertTrue($auditor->hasProvider(EloquentProvider::class));
    }

    public function testAuditorUsesSymfonyDispatcher(): void
    {
        $auditor = $this->app->make(Auditor::class);
        self::assertInstanceOf(EventDispatcher::class, $auditor->getEventDispatcher());
    }

    public function testDefaultConfigValues(): void
    {
        $config = $this->app->make('config')->get('auditor');

        self::assertTrue($config['enabled']);
        self::assertSame('UTC', $config['timezone']);
        self::assertSame('', $config['table_prefix']);
        self::assertSame('_audit', $config['table_suffix']);
        self::assertSame([], $config['ignored_columns']);
        self::assertSame([], $config['entities']);
        self::assertFalse($config['viewer']['enabled']);
    }

    public function testSymfonyDispatcherIsDistinctFromLaravelDispatcher(): void
    {
        $symfonyDispatcher = $this->app->make(EventDispatcher::class);
        $laravelDispatcher = $this->app->make('events');

        self::assertNotSame($symfonyDispatcher, $laravelDispatcher);
    }

    public function testSingletonBinding(): void
    {
        $auditor1 = $this->app->make(Auditor::class);
        $auditor2 = $this->app->make(Auditor::class);

        self::assertSame($auditor1, $auditor2);
    }
}
