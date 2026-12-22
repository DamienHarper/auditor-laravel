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
use DH\AuditorLaravel\Http\Middleware\AuthorizeViewer;
use DH\AuditorLaravel\Http\Middleware\EnsureAuditorIsEnabled;
use DH\AuditorLaravel\Security\RoleChecker;
use DH\AuditorLaravel\Security\SecurityProvider;
use DH\AuditorLaravel\Tests\Fixtures\InvokableFixture;
use DH\AuditorLaravel\User\UserProvider;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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

    public function testEloquentProviderIsBuiltAtBoot(): void
    {
        // Built at boot, the provider listens to the model events before anything else asks for it
        $this->assertTrue($this->app->resolved(EloquentProvider::class));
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

    /**
     * @param array{enabled: bool, page_size: int} $expected
     */
    #[DataProvider('provideViewerOptionsCases')]
    public function testViewerOptions(mixed $viewer, array $expected): void
    {
        $options = AuditorServiceProvider::viewerOptions($viewer);

        $this->assertSame($expected, ['enabled' => $options['enabled'], 'page_size' => $options['page_size']]);
    }

    /**
     * @return iterable<string, array{mixed, array{enabled: bool, page_size: int}}>
     */
    public static function provideViewerOptionsCases(): iterable
    {
        yield 'true' => [true, ['enabled' => true, 'page_size' => 50]];

        yield 'false' => [false, ['enabled' => false, 'page_size' => 50]];

        yield 'env "1"' => [['enabled' => '1', 'page_size' => 25], ['enabled' => true, 'page_size' => 25]];

        yield 'env "true"' => [['enabled' => 'true'], ['enabled' => true, 'page_size' => 50]];

        yield 'env "0"' => [['enabled' => '0'], ['enabled' => false, 'page_size' => 50]];

        yield 'env null' => [['enabled' => null], ['enabled' => false, 'page_size' => 50]];

        yield 'unreadable' => [['enabled' => 'maybe'], ['enabled' => false, 'page_size' => 50]];

        yield 'no enabled key' => [['page_size' => 10], ['enabled' => false, 'page_size' => 10]];

        yield 'page size string' => [['enabled' => true, 'page_size' => '20'], ['enabled' => true, 'page_size' => 20]];

        yield 'page size 0' => [['enabled' => true, 'page_size' => 0], ['enabled' => true, 'page_size' => 50]];

        yield 'negative page size' => [['enabled' => true, 'page_size' => -5], ['enabled' => true, 'page_size' => 50]];
    }

    public function testViewerOptionsDefaults(): void
    {
        $options = AuditorServiceProvider::viewerOptions(true);
        $this->assertSame(['web', 'auth'], $options['middleware']);
        $this->assertSame('audit', $options['prefix']);

        $options = AuditorServiceProvider::viewerOptions(['enabled' => true, 'middleware' => ['web'], 'prefix' => 'history']);
        $this->assertSame(['web'], $options['middleware']);
        $this->assertSame('history', $options['prefix']);
    }

    #[TestWith([null, 'auditor::layout'])]
    #[TestWith(['', 'auditor::layout'])]
    #[TestWith(['layouts.audit', 'layouts.audit'])]
    public function testTheLayoutOfTheViewer(mixed $layout, string $expected): void
    {
        $this->assertSame('auditor::layout', AuditorServiceProvider::viewerOptions(true)['layout']);
        $this->assertSame($expected, AuditorServiceProvider::viewerOptions(['enabled' => true, 'layout' => $layout])['layout']);
    }

    public function testALayoutOfTheViewerThatIsNotAViewNameThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "auditor.viewer.layout" option must be the name of a view, such as "layouts.audit"; bool given.');

        AuditorServiceProvider::viewerOptions(['enabled' => true, 'layout' => true]);
    }

    public function testThePageSizeAppliesWithoutTheViewer(): void
    {
        config()->set('auditor.viewer', ['enabled' => false, 'page_size' => 10]);
        $this->app->forgetInstance(EloquentProviderConfiguration::class);

        $configuration = $this->app->make(EloquentProviderConfiguration::class);
        $this->assertFalse($configuration->isViewerEnabled());
        $this->assertSame(10, $configuration->getViewerPageSize(), 'The one of <x-auditor::history>.');
    }

    #[TestWith([null, null])]
    #[TestWith(['', null])]
    #[TestWith(['admin.example.com', 'admin.example.com'])]
    #[TestWith(['my_app.test', 'my_app.test'])]
    #[TestWith(['localhost', 'localhost'])]
    public function testTheDomainOfTheViewer(mixed $domain, ?string $expected): void
    {
        $this->assertNull(AuditorServiceProvider::viewerOptions(true)['domain']);
        $this->assertSame($expected, AuditorServiceProvider::viewerOptions(['enabled' => true, 'domain' => $domain])['domain']);
    }

    #[TestWith([['admin.example.com'], 'array'])]
    #[TestWith(['{tenant}.example.com', '"{tenant}.example.com"'])]
    #[TestWith(['admin.localhost:8000', '"admin.localhost:8000"'])]
    #[TestWith(['*.example.com', '"*.example.com"'])]
    #[TestWith(['.example.com', '".example.com"'])]
    #[TestWith(['https://admin.example.com', '"https://admin.example.com"'])]
    public function testADomainOfTheViewerThatIsNotAHostNameThrows(mixed $domain, string $given): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "auditor.viewer.domain" option must be a host name without scheme, port nor parameter, such as "admin.example.com"; '.$given.' given.');

        AuditorServiceProvider::viewerOptions(['enabled' => true, 'domain' => $domain]);
    }

    #[TestWith([null, true])]
    #[TestWith([true, true])]
    #[TestWith(['', true])]
    #[TestWith([false, false])]
    #[TestWith(['0', false])]
    #[TestWith(['off', false])]
    public function testTheIntegrityOfTheViewerIsOnByDefault(mixed $integrity, bool $expected): void
    {
        $this->assertTrue(AuditorServiceProvider::viewerOptions(true)['integrity']);
        $this->assertSame($expected, AuditorServiceProvider::viewerOptions(['enabled' => true, 'integrity' => $integrity])['integrity']);
    }

    #[TestWith(['maybe', 'The "auditor.viewer.integrity" option must be a boolean; "maybe" given.'])]
    #[TestWith([[], 'The "auditor.viewer.integrity" option must be a boolean; array given.'])]
    public function testAnIntegrityOfTheViewerThatCannotBeReadThrows(mixed $integrity, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        AuditorServiceProvider::viewerOptions(['enabled' => true, 'integrity' => $integrity]);
    }

    /**
     * @param array{enabled: bool, days: int, layout: string, cache: array{enabled: bool, store: ?string, ttl: int}} $expected
     */
    #[DataProvider('provideActivityGraphOptionsCases')]
    public function testActivityGraphOptions(mixed $graph, array $expected): void
    {
        $this->assertSame($expected, AuditorServiceProvider::activityGraphOptions($graph));
        $this->assertSame($expected, AuditorServiceProvider::viewerOptions(['activity_graph' => $graph])['activity_graph']);
    }

    /**
     * @return iterable<string, array{mixed, array{enabled: bool, days: int, layout: string, cache: array{enabled: bool, store: ?string, ttl: int}}}>
     */
    public static function provideActivityGraphOptionsCases(): iterable
    {
        $defaults = ['enabled' => true, 'days' => 30, 'layout' => 'bottom', 'cache' => ['enabled' => true, 'store' => null, 'ttl' => 300]];

        yield 'defaults' => [[], $defaults];

        yield 'null: the defaults' => [null, $defaults];

        yield 'false' => [false, array_replace($defaults, ['enabled' => false])];

        yield 'env "0"' => [['enabled' => '0'], array_replace($defaults, ['enabled' => false])];

        yield 'env "true"' => [['enabled' => 'true'], $defaults];

        yield 'days as a string' => [['days' => '7'], array_replace($defaults, ['days' => 7])];

        yield 'days above 30' => [['days' => 90], $defaults];

        yield 'days below 1' => [['days' => 0], array_replace($defaults, ['days' => 1])];

        yield 'days unreadable' => [['days' => 'week'], $defaults];

        yield 'inline layout' => [['layout' => 'inline'], array_replace($defaults, ['layout' => 'inline'])];

        yield 'unknown layout' => [['layout' => 'top'], $defaults];

        yield 'cache off' => [['cache' => false], array_replace($defaults, ['cache' => ['enabled' => false, 'store' => null, 'ttl' => 300]])];

        yield 'cache env "off"' => [['cache' => ['enabled' => 'off']], array_replace($defaults, ['cache' => ['enabled' => false, 'store' => null, 'ttl' => 300]])];

        yield 'cache store and ttl' => [['cache' => ['store' => 'redis', 'ttl' => '60']], array_replace($defaults, ['cache' => ['enabled' => true, 'store' => 'redis', 'ttl' => 60]])];

        yield 'cache null: the defaults' => [['cache' => null], $defaults];

        yield 'empty store, negative ttl' => [['cache' => ['store' => '', 'ttl' => -1]], array_replace($defaults, ['cache' => ['enabled' => true, 'store' => null, 'ttl' => 0]])];
    }

    /**
     * @param array{enabled: bool, store: ?string, ttl: int} $expected
     */
    #[DataProvider('provideViewerCacheOptionsCases')]
    public function testViewerCacheOptions(mixed $viewer, array $expected): void
    {
        $this->assertSame($expected, AuditorServiceProvider::viewerOptions($viewer)['cache']);
    }

    /**
     * @return iterable<string, array{mixed, array{enabled: bool, store: ?string, ttl: int}}>
     */
    public static function provideViewerCacheOptionsCases(): iterable
    {
        $defaults = ['enabled' => true, 'store' => null, 'ttl' => 300];

        yield 'defaults' => [true, $defaults];

        yield 'null: the defaults' => [['cache' => null], $defaults];

        yield 'on without the graph' => [['activity_graph' => false], $defaults];

        yield 'false' => [['cache' => false], array_replace($defaults, ['enabled' => false])];

        yield 'env "off"' => [['cache' => ['enabled' => 'off']], array_replace($defaults, ['enabled' => false])];

        yield 'store and ttl' => [['cache' => ['store' => 'redis', 'ttl' => '60']], ['enabled' => true, 'store' => 'redis', 'ttl' => 60]];

        yield 'empty store, negative ttl' => [['cache' => ['store' => '', 'ttl' => -1]], array_replace($defaults, ['ttl' => 0])];

        yield 'unreadable: the defaults' => [['cache' => ['enabled' => 'maybe', 'store' => 12, 'ttl' => '1 hour']], $defaults];

        $former = ['enabled' => false, 'cache' => ['enabled' => false, 'store' => 'redis', 'ttl' => 60]];

        yield 'the former place' => [['activity_graph' => $former], $former['cache']];

        yield 'both places: "viewer.cache" first, key by key' => [['cache' => ['enabled' => true, 'store' => null, 'ttl' => 3_600], 'activity_graph' => $former], ['enabled' => true, 'store' => 'redis', 'ttl' => 3_600]];
    }

    /**
     * @param array{enabled: bool, channel: ?string} $expected
     */
    #[DataProvider('provideAccessLogOptionsCases')]
    public function testAccessLogOptions(mixed $accessLog, array $expected): void
    {
        $this->assertSame($expected, AuditorServiceProvider::accessLogOptions($accessLog));
        $this->assertSame($expected, AuditorServiceProvider::viewerOptions(['access_log' => $accessLog])['access_log']);
    }

    /**
     * @return iterable<string, array{mixed, array{enabled: bool, channel: ?string}}>
     */
    public static function provideAccessLogOptionsCases(): iterable
    {
        yield 'null: off' => [null, ['enabled' => false, 'channel' => null]];

        yield 'empty: off' => [[], ['enabled' => false, 'channel' => null]];

        yield 'true' => [true, ['enabled' => true, 'channel' => null]];

        yield 'env "on"' => ['on', ['enabled' => true, 'channel' => null]];

        yield 'env "1" and a channel' => [['enabled' => '1', 'channel' => 'audit'], ['enabled' => true, 'channel' => 'audit']];

        yield 'env "false"' => [['enabled' => 'false', 'channel' => 'audit'], ['enabled' => false, 'channel' => 'audit']];

        yield 'unreadable' => [['enabled' => 'maybe'], ['enabled' => false, 'channel' => null]];

        yield 'empty channel: the default one' => [['enabled' => true, 'channel' => ''], ['enabled' => true, 'channel' => null]];

        yield 'channel that is not a name' => [['enabled' => true, 'channel' => ['audit']], ['enabled' => true, 'channel' => null]];
    }

    #[TestWith(['1', true])]
    #[TestWith(['0', false])]
    #[TestWith([null, false])]
    public function testEnvironmentValueOfTheViewer(?string $value, bool $enabled): void
    {
        $this->app->make('config')->set('auditor.viewer.enabled', $value);
        $this->app->forgetInstance(EloquentProviderConfiguration::class);

        $this->assertSame($enabled, $this->app->make(EloquentProviderConfiguration::class)->isViewerEnabled());
    }

    #[TestWith(['off', false])]
    #[TestWith(['0', false])]
    #[TestWith(['1', true])]
    #[TestWith(['maybe', true])]
    public function testEnvironmentValueOfAuditing(string $value, bool $enabled): void
    {
        $this->app->make('config')->set('auditor.enabled', $value);
        $this->app->forgetInstance(AuditorConfiguration::class);

        $this->assertSame($enabled, $this->app->make(AuditorConfiguration::class)->enabled);
    }

    public function testNoPruningIsScheduledByDefault(): void
    {
        $this->assertSame([], $this->auditCleanEvents());
    }

    #[DefineEnvironment('schedulePruning')]
    public function testPruningIsScheduledWithTheRetentionPoliciesOnly(): void
    {
        $events = $this->auditCleanEvents();

        $this->assertCount(1, $events);
        $this->assertSame('0 3 * * *', $events[0]->expression);
        $this->assertStringEndsWith("'artisan' audit:clean --policies --force --isolated", (string) $events[0]->command);
    }

    #[TestWith([null, ['schedule' => null, 'default_max_age' => null]])]
    #[TestWith([['schedule' => '', 'default_max_age' => ''], ['schedule' => null, 'default_max_age' => null]])]
    #[TestWith([['schedule' => '@daily', 'default_max_age' => 'P1Y'], ['schedule' => '@daily', 'default_max_age' => 'P1Y']])]
    public function testRetentionOptionsAreNormalized(mixed $retention, array $expected): void
    {
        $this->assertSame($expected, AuditorServiceProvider::retentionOptions($retention));
    }

    #[TestWith(['daily', 'The "auditor.retention" option must be an array with the "schedule" and "default_max_age" keys.'])]
    #[TestWith([['schedule' => 'every day'], 'The "auditor.retention.schedule" option must be a cron expression, such as "0 3 * * *" or "@daily"; "every day" given.'])]
    #[TestWith([['schedule' => 3], 'The "auditor.retention.schedule" option must be a cron expression, such as "0 3 * * *" or "@daily"; int given.'])]
    #[TestWith([['default_max_age' => 'P0D'], 'The "auditor.retention.default_max_age" option must be an ISO 8601 duration greater than zero, such as "P12M"; "P0D" given.'])]
    #[TestWith([['default_max_age' => 365], 'The "auditor.retention.default_max_age" option must be an ISO 8601 duration greater than zero, such as "P12M"; int given.'])]
    public function testInvalidRetentionOptionsAreRefused(mixed $retention, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        AuditorServiceProvider::retentionOptions($retention);
    }

    #[TestWith(['Europe/Paris', 'Europe/Paris'])]
    #[TestWith(['+02:00', '+02:00'])]
    #[TestWith(['', 'UTC'])]
    #[TestWith([null, 'UTC'])]
    public function testTimezoneIsReadFromTheEnvironment(?string $value, string $expected): void
    {
        $this->app->make('config')->set('auditor.timezone', $value);
        $this->app->forgetInstance(AuditorConfiguration::class);

        $this->assertSame($expected, $this->app->make(AuditorConfiguration::class)->timezone);
    }

    #[TestWith(['Europe/Pari'])]
    #[TestWith([2])]
    public function testAnInvalidTimezoneIsRefused(mixed $value): void
    {
        $this->app->make('config')->set('auditor.timezone', $value);
        $this->app->forgetInstance(AuditorConfiguration::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "auditor.timezone" option must be a timezone, such as "UTC" or "Europe/Paris".');

        $this->app->make(AuditorConfiguration::class);
    }

    #[TestWith(['s3cr3t', 's3cr3t'])]
    #[TestWith(['', null])]
    #[TestWith([null, null])]
    public function testMaskSecretIsPassedToTheProvider(?string $value, ?string $expected): void
    {
        $this->app->make('config')->set('auditor.mask_secret', $value);
        $this->app->forgetInstance(EloquentProviderConfiguration::class);

        $this->assertSame($expected, $this->app->make(EloquentProviderConfiguration::class)->getMaskSecret());
    }

    #[TestWith(['user_provider'])]
    #[TestWith(['security_provider'])]
    #[TestWith(['role_checker'])]
    #[TestWith(['extra_data_provider'])]
    public function testCallableOptionTakesAnInvokableClass(string $option): void
    {
        $this->app->make('config')->set('auditor.'.$option, InvokableFixture::class);
        $this->app->forgetInstance(AuditorConfiguration::class);

        $configuration = $this->app->make(AuditorConfiguration::class);
        $callable = match ($option) {
            'user_provider' => $configuration->getUserProvider(),
            'security_provider' => $configuration->getSecurityProvider(),
            'role_checker' => $configuration->getRoleChecker(),
            default => $configuration->getExtraDataProvider(),
        };

        $this->assertInstanceOf(InvokableFixture::class, $callable);
    }

    public function testCallableOptionTakesAClosure(): void
    {
        $closure = static fn (): array => ['tenant' => 'acme'];
        $this->app->make('config')->set('auditor.extra_data_provider', $closure);
        $this->app->forgetInstance(AuditorConfiguration::class);

        $this->assertSame($closure, $this->app->make(AuditorConfiguration::class)->getExtraDataProvider());
    }

    public function testImpersonatorResolverRefusesAnythingElse(): void
    {
        $this->app->make('config')->set('auditor.impersonator_resolver', 42);
        $this->app->forgetInstance(UserProvider::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "auditor.impersonator_resolver" option must be a callable or the name of an invokable class, int given.');

        $this->app->make(UserProvider::class);
    }

    public function testDefaultSecurityProvider(): void
    {
        $this->assertInstanceOf(SecurityProvider::class, $this->app->make(AuditorConfiguration::class)->getSecurityProvider());
    }

    public function testCallableOptionRefusesAnythingElse(): void
    {
        $this->app->make('config')->set('auditor.user_provider', 'App\Audit\Missing');
        $this->app->forgetInstance(AuditorConfiguration::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "auditor.user_provider" option must be a callable or the name of an invokable class, string given.');

        $this->app->make(AuditorConfiguration::class);
    }

    #[DefineEnvironment('enableTheViewerWithAnEnvironmentValue')]
    public function testEnvironmentValueLoadsTheViewerRoutes(): void
    {
        $this->assertTrue($this->app->make('router')->has('auditor.index'));
    }

    #[DefineEnvironment('disableTheViewerWithAnEnvironmentValue')]
    public function testEnvironmentValueLeavesOutTheViewerRoutes(): void
    {
        $this->assertFalse($this->app->make('router')->has('auditor.index'));
    }

    #[DefineEnvironment('enableTheViewerWithABoolean')]
    public function testBooleanViewerLoadsTheRoutesWithTheirDefaults(): void
    {
        $route = $this->app->make('router')->getRoutes()->getByName('auditor.index');

        $this->assertNotNull($route);
        $this->assertSame('audit', $route->getPrefix());
        // no access log by default
        $this->assertSame([EnsureAuditorIsEnabled::class, 'web', 'auth', AuthorizeViewer::class], $route->middleware());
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

    protected function enableTheViewerWithAnEnvironmentValue(Application $app): void
    {
        $app->make('config')->set('auditor.viewer.enabled', '1');
    }

    protected function disableTheViewerWithAnEnvironmentValue(Application $app): void
    {
        $app->make('config')->set('auditor.viewer.enabled', '0');
    }

    protected function enableTheViewerWithABoolean(Application $app): void
    {
        $app->make('config')->set('auditor.viewer', true);
    }

    protected function schedulePruning(Application $app): void
    {
        $app['config']->set('auditor.retention', ['schedule' => '0 3 * * *']);
    }

    /**
     * @return list<Event>
     */
    private function auditCleanEvents(): array
    {
        return array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'audit:clean'),
        ));
    }
}
