<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Http;

use DH\Auditor\Auditor;
use DH\AuditorLaravel\Http\Middleware\AuthorizeViewer;
use DH\AuditorLaravel\Http\Middleware\LogViewerAccess;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The access log of the viewer and of the export.
 *
 * @internal
 */
#[CoversClass(LogViewerAccess::class)]
#[DefineEnvironment('logTheAccesses')]
final class LogViewerAccessTest extends TestCase
{
    private const string POST = 'DH-AuditorLaravel-Tests-Fixtures-Post';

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

    public function testAGrantedRequestIsLogged(): void
    {
        $post = Post::create(['title' => 'First']);
        $this->actingAs($this->user(42, 'jane@example.com'));

        $this->get('/audit/'.self::POST.'/'.$post->id.'?what=update&when=7&who=bob&on=App-Models-Note&page=2&utm_source=mail&x=1')->assertOk();

        $record = $this->record();
        $this->assertSame(Level::Info, $record->level);
        // the route in the message itself: a channel without "replace_placeholders" would leave a placeholder
        $this->assertSame('Audit viewer request: auditor.entity', $record->message);
        $this->assertSame([
            'route' => 'auditor.entity',
            'method' => 'GET',
            'route_params' => ['entity' => self::POST, 'id' => (string) $post->id],
            // the filter values are hidden, the closed-set ones kept
            'query' => ['what' => 'update', 'when' => '7', 'who' => '***', 'on' => '***', 'page' => '2'],
            'unknown_params' => 2,
            'status' => 200,
            'user' => 'jane@example.com',
            'impersonator' => null,
            'ip' => '127.0.0.1',
        ], $record->context);
    }

    /**
     * The form sends the strategy in its body: neither its token nor the fingerprint of the plan are logged.
     */
    public function testARevertIsToldFromItsPlan(): void
    {
        $request = Request::create('/audit/transaction/01/revert?q=1', 'POST', ['conflict' => 'overwrite', '_token' => 'secret', 'plan' => 'fingerprint']);

        $this->app->make(LogViewerAccess::class)->handle($request, static fn (): Response => new Response());

        $context = $this->record()->context;
        $this->assertSame(['POST', ['conflict' => 'overwrite'], 1], [$context['method'], $context['query'], $context['unknown_params']]);
    }

    public function testTheAccessLogRunsBeforeTheOtherMiddleware(): void
    {
        $route = $this->app->make('router')->getRoutes()->getByName('auditor.export');

        $this->assertNotNull($route);
        $this->assertSame(LogViewerAccess::class, $route->middleware()[0] ?? null);
    }

    public function testAnExportIsLoggedWithItsModel(): void
    {
        $this->actingAs($this->user(42, 'jane@example.com'));

        $this->get('/audit/export?format=csv&entity='.self::POST.'&from=2026-01-01&anonymize=1')->assertOk();

        $record = $this->record();
        $this->assertSame('auditor.export', $record->context['route']);
        $this->assertSame([], $record->context['route_params']);
        $this->assertSame(['format' => 'csv', 'entity' => self::POST, 'from' => '***', 'anonymize' => '1'], $record->context['query']);
    }

    /**
     * Only the values of a closed set are kept: any other value of a known parameter is hidden.
     */
    #[TestWith(['format', 'xml'])]
    #[TestWith(['anonymize', 'yes'])]
    #[TestWith(['attached', '2'])]
    #[TestWith(['what', 'delete'])]
    #[TestWith(['type', 'secret'])]
    #[TestWith(['origin', 'cron'])]
    #[TestWith(['when', '8'])]
    #[TestWith(['sort', 'random'])]
    #[TestWith(['conflict', 'force'])]
    #[TestWith(['page', '1e3'])]
    #[TestWith(['page', '1234567890'])]
    #[TestWith(['entity', 'App-Models-Unknown'])]
    #[TestWith(['id', '42'])]
    #[TestWith(['root', 'App\Models\Post:42'])]
    #[TestWith(['details', '01JABCDEFGHJKMNPQRSTVWXYZ0'])]
    public function testAValueOutsideItsSetIsHidden(string $name, string $value): void
    {
        $this->get('/audit?'.http_build_query([$name => $value]));

        $this->assertSame([$name => LogViewerAccess::HIDDEN_VALUE], $this->record()->context['query']);
    }

    #[TestWith(['format', 'ndjson'])]
    #[TestWith(['anonymize', 'false'])]
    #[TestWith(['attached', '0'])]
    #[TestWith(['type', 'dissociate'])]
    #[TestWith(['origin', 'console'])]
    #[TestWith(['when', '90'])]
    #[TestWith(['sort', 'count_desc'])]
    #[TestWith(['conflict', 'skip'])]
    #[TestWith(['page', '123456789'])]
    public function testAValueOfItsSetIsKept(string $name, string $value): void
    {
        $this->get('/audit?'.http_build_query([$name => $value]));

        $this->assertSame([$name => $value], $this->record()->context['query']);
    }

    public function testAnArrayValueIsHidden(): void
    {
        $this->get('/audit?format[]=csv');

        $this->assertSame(['format' => LogViewerAccess::HIDDEN_VALUE], $this->record()->context['query']);
    }

    #[DefineEnvironment('restrictThePostsToAuditors')]
    public function testARequestRefusedByTheViewRolesIsLogged(): void
    {
        $this->actingAs($this->user(42, 'jane@example.com'));

        $this->get('/audit/'.self::POST)->assertForbidden();

        $this->assertSame(403, $this->record()->context['status']);
    }

    public function testARequestRefusedByTheViewAuditGateIsLogged(): void
    {
        Gate::define(AuthorizeViewer::ABILITY, static fn (?User $user): bool => false);

        $this->get('/audit/export')->assertForbidden();

        $record = $this->record();
        $this->assertSame(403, $record->context['status']);
        $this->assertNull($record->context['user']);
    }

    #[DefineEnvironment('requireALogin')]
    public function testAGuestSentToTheLoginPageIsLogged(): void
    {
        $this->get('/audit')->assertRedirect('/login');

        $record = $this->record();
        $this->assertSame(302, $record->context['status']);
        $this->assertNull($record->context['user']);
    }

    #[DefineEnvironment('resolveAnImpersonator')]
    public function testTheImpersonatorIsLogged(): void
    {
        $this->actingAs($this->user(42, 'jane@example.com'));

        $this->get('/audit')->assertOk();

        $record = $this->record();
        $this->assertSame('jane@example.com', $record->context['user']);
        $this->assertSame('admin@example.com', $record->context['impersonator']);
    }

    #[DefineEnvironment('anonymizeTheIps')]
    public function testTheIpComesFromTheSecurityProvider(): void
    {
        $this->get('/audit', ['REMOTE_ADDR' => '192.168.1.42'])->assertOk();

        $this->assertSame('192.168.1.0', $this->record()->context['ip']);
    }

    #[DefineEnvironment('withoutSecurityProvider')]
    public function testTheIpIsNullWithoutSecurityProvider(): void
    {
        $this->get('/audit')->assertOk();

        $this->assertNull($this->record()->context['ip']);
    }

    public function testNothingIsLoggedWhileAuditorIsDisabled(): void
    {
        $this->app->make(Auditor::class)->getConfiguration()->disable();

        $this->get('/audit')->assertNotFound();

        $this->assertSame([], $this->handler()->getRecords());
    }

    #[DefineEnvironment('turnTheAccessLogOff')]
    public function testNothingIsLoggedByDefault(): void
    {
        $this->get('/audit')->assertOk();

        $this->assertSame([], $this->handler()->getRecords());
    }

    #[DefineEnvironment('logToTheDefaultChannel')]
    public function testTheDefaultChannelWithoutChannel(): void
    {
        $this->get('/audit')->assertOk();

        $this->assertSame('auditor.index', $this->record('default_channel')->context['route']);
        $this->assertSame([], $this->handler()->getRecords());
    }

    protected function logTheAccesses(Application $app): void
    {
        // the "web" group encrypts the cookies of the session
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('auditor.viewer', ['enabled' => true, 'middleware' => ['web'], 'access_log' => ['enabled' => true, 'channel' => 'audit_access']]);
        $app['config']->set('auditor.entities', [Post::class => []]);
        $app['config']->set('logging.channels.audit_access', ['driver' => 'monolog', 'handler' => TestHandler::class]);
    }

    protected function restrictThePostsToAuditors(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['roles' => ['view' => ['auditor']]]]);
    }

    protected function requireALogin(Application $app): void
    {
        $app['config']->set('auditor.viewer.middleware', ['web', 'auth']);
        Route::get('/login', static fn (): string => 'Log in')->name('login');
    }

    protected function resolveAnImpersonator(Application $app): void
    {
        $app['config']->set('auditor.impersonator_resolver', fn (): Authenticatable => $this->user(1, 'admin@example.com'));
    }

    protected function anonymizeTheIps(Application $app): void
    {
        $app['config']->set('auditor.anonymize_ip', true);
    }

    protected function withoutSecurityProvider(Application $app): void
    {
        $app['config']->set('auditor.security_provider', static fn (): array => [null, null]);
    }

    protected function turnTheAccessLogOff(Application $app): void
    {
        $app['config']->set('auditor.viewer.access_log', null);
    }

    protected function logToTheDefaultChannel(Application $app): void
    {
        $app['config']->set('auditor.viewer.access_log.channel', null);
        $app['config']->set('logging.channels.default_channel', ['driver' => 'monolog', 'handler' => TestHandler::class]);
        $app['config']->set('logging.default', 'default_channel');
    }

    private function user(int $id, string $email): User
    {
        $user = new User(['email' => $email]);
        $user->id = $id;

        return $user;
    }

    private function handler(string $channel = 'audit_access'): TestHandler
    {
        $logger = $this->app->make('log')->channel($channel)->getLogger();
        $this->assertInstanceOf(Logger::class, $logger);
        $handler = $logger->getHandlers()[0] ?? null;
        $this->assertInstanceOf(TestHandler::class, $handler);

        return $handler;
    }

    private function record(string $channel = 'audit_access'): LogRecord
    {
        $records = $this->handler($channel)->getRecords();
        $this->assertCount(1, $records);

        return $records[0];
    }
}
