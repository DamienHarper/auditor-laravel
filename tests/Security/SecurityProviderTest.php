<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Security;

use DH\Auditor\Configuration;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\Security\IpAnonymizingSecurityProvider;
use DH\AuditorLaravel\Security\SecurityProvider;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The client IP and the guard of an HTTP request are stored in the blame; not those of a command.
 *
 * @internal
 */
#[CoversClass(SecurityProvider::class)]
#[CoversClass(IpAnonymizingSecurityProvider::class)]
final class SecurityProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        $this->artisan('audit:schema:update')->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        DB::connection('testing')->getSchemaBuilder()->dropIfExists('posts_audit');
        $this->dropPostTable();
        parent::tearDown();
    }

    public function testHttpRequestIsBlamedWithItsIpAndGuard(): void
    {
        $this->actingAs($this->user())->withServerVariables(['REMOTE_ADDR' => '192.168.1.42'])->post('/posts')->assertOk();

        $entry = $this->lastEntry();
        $this->assertSame('192.168.1.42', $entry->ip);
        $this->assertSame('web', $entry->userFirewall);
    }

    public function testGuestRequestIsBlamedWithItsIpWithoutGuard(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.42'])->post('/posts')->assertOk();

        $entry = $this->lastEntry();
        $this->assertSame('192.168.1.42', $entry->ip);
        $this->assertNull($entry->userFirewall);
    }

    public function testRequestWithoutRouteOfAnApplicationNotRunningInTheConsoleIsBlamed(): void
    {
        // A global middleware runs before routing: the request has no route yet
        new \ReflectionProperty($this->app, 'isRunningInConsole')->setValue($this->app, false);
        $this->app->instance('request', Request::create('/posts', 'POST', server: ['REMOTE_ADDR' => '192.168.1.42']));
        $this->actingAs($this->user());

        $this->assertSame(['192.168.1.42', 'web'], ($this->app->make(SecurityProvider::class))());
    }

    #[DefineEnvironment('anonymizeIp')]
    public function testIpIsAnonymized(): void
    {
        $this->actingAs($this->user())->withServerVariables(['REMOTE_ADDR' => '192.168.1.42'])->post('/posts')->assertOk();

        $entry = $this->lastEntry();
        $this->assertSame('192.168.1.0', $entry->ip);
        $this->assertSame('web', $entry->userFirewall);
    }

    public function testChangesOutsideARequestHaveNoIpNorGuard(): void
    {
        Post::create(['title' => 'From a command']);

        $entry = $this->lastEntry();
        $this->assertNull($entry->ip);
        $this->assertNull($entry->userFirewall);
    }

    #[DefineEnvironment('anonymizeIpOfACustomProvider')]
    public function testIpOfACustomProviderIsAnonymized(): void
    {
        $this->assertSame(['2001:db8::', 'api'], ($this->app->make(Configuration::class)->getSecurityProvider())());
    }

    public function testAnonymizingRefusesAProviderThatReturnsNoArray(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The security provider must return an array [client IP, guard name], string returned.');

        new IpAnonymizingSecurityProvider(static fn (): string => '10.0.0.1')();
    }

    public function testAnonymizingKeepsAValueThatIsNoIp(): void
    {
        $this->assertSame([null, 'web'], new IpAnonymizingSecurityProvider(static fn (): array => [null, 'web'])());
    }

    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true]]);
    }

    #[\Override]
    protected function defineRoutes($router): void
    {
        $router->post('/posts', static function (): string {
            Post::create(['title' => 'From a request']);

            return 'ok';
        });
    }

    protected function anonymizeIp(Application $app): void
    {
        $app['config']->set('auditor.anonymize_ip', 'true');
    }

    protected function anonymizeIpOfACustomProvider(Application $app): void
    {
        $app['config']->set('auditor.anonymize_ip', true);
        $app['config']->set('auditor.security_provider', static fn (): array => ['2001:db8::1234:5678', 'api']);
    }

    private function user(): User
    {
        $user = new User(['email' => 'jane@example.com']);
        $user->id = 42;

        return $user;
    }

    private function lastEntry(): Entry
    {
        $entries = $this->app->make(Reader::class)->createQuery(Post::class)->execute();
        $entry = reset($entries);
        $this->assertInstanceOf(Entry::class, $entry);

        return $entry;
    }
}
