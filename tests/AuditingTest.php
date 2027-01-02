<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use DH\Auditor\Configuration;
use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Blame\AgentBlame;
use DH\AuditorLaravel\Tests\Fixtures\Agents\RenamePost;
use DH\AuditorLaravel\Tests\Fixtures\Agents\SupportAgent;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\User;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\Events\InvokingTool;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Changes made through Eloquent in a Laravel application are written to the audit tables, in the current format.
 *
 * @internal
 */
#[CoversClass(AuditorServiceProvider::class)]
final class AuditingTest extends TestCase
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

    public function testInsertUpdateAndDeleteAreAudited(): void
    {
        $post = Post::create(['title' => 'First', 'body' => 'Body']);
        $post->update(['title' => 'Second']);
        $post->delete();

        $entries = $this->entries();

        $this->assertSame(['remove', 'update', 'insert'], \array_map(static fn (Entry $entry): string => $entry->type, $entries));
        $this->assertSame('First', $entries[1]->getDiffs()['title']['old']);
        $this->assertSame('Second', $entries[1]->getDiffs()['title']['new']);

        foreach ($entries as $entry) {
            $this->assertSame(2, $entry->schemaVersion);
            $this->assertSame((string) $post->getKey(), $entry->objectId);
        }
    }

    public function testChangesOfATransactionShareTheirTransactionId(): void
    {
        DB::connection('testing')->transaction(static function (): void {
            Post::create(['title' => 'First']);
            Post::create(['title' => 'Second']);
        });

        $entries = $this->entries();

        $this->assertCount(2, $entries);
        $this->assertNotNull($entries[0]->transactionId);
        $this->assertSame($entries[0]->transactionId, $entries[1]->transactionId);
    }

    public function testTheAuthenticatedUserIsBlamed(): void
    {
        $user = new User(['email' => 'jane@example.com']);
        $user->id = 42;
        $this->actingAs($user);

        Post::create(['title' => 'First']);

        $entry = $this->entries()[0];

        $this->assertSame('42', $entry->userId);
        $this->assertSame('jane@example.com', $entry->username);
        $this->assertSame(User::class, $entry->userFqdn);
    }

    #[DefineEnvironment('resolveAnImpersonator')]
    public function testTheImpersonatorIsBlamed(): void
    {
        $user = new User(['email' => 'jane@example.com']);
        $user->id = 42;
        $this->actingAs($user);

        Post::create(['title' => 'First']);

        $this->assertSame(['id' => '1', 'username' => 'admin@example.com', 'fqdn' => User::class], $this->entries()[0]->impersonator);
    }

    public function testLaravelListenersOfLifecycleEventRunBeforeTheEntryIsWritten(): void
    {
        Event::listen(LifecycleEvent::class, static function (LifecycleEvent $event): void {
            $payload = $event->getPayload();
            $payload['extra_data'] = json_encode(['title' => $event->entity instanceof Post ? $event->entity->title : null], JSON_THROW_ON_ERROR);
            $event->setPayload($payload);
        });

        Post::create(['title' => 'Listened']);

        $this->assertSame(['title' => 'Listened'], $this->entries()[0]->extraData);
    }

    public function testALaravelListenerCannotPreventTheEntryFromBeingWritten(): void
    {
        Event::listen(LifecycleEvent::class, static function (LifecycleEvent $event): void {
            $event->stopPropagation();
        });

        Post::create(['title' => 'Stopped']);

        $this->assertCount(1, $this->entries());
    }

    #[DataProvider('provideAnOctaneOperationStartsWithoutStateOfThePreviousOneCases')]
    #[DefineEnvironment('writeOneByOne')]
    public function testAnOctaneOperationStartsWithoutStateOfThePreviousOne(string $event): void
    {
        $stack = $this->app->make(BlameContextStack::class);
        $stack->push(new BlameContext('import'));
        $agentBlame = $this->app->make(AgentBlame::class);
        $agentBlame->onInvokingTool(new InvokingTool('run', 'call', new SupportAgent(), new RenamePost(), []));
        Post::create(['title' => 'Previous operation']);
        $preparedStatements = new \ReflectionProperty(EloquentProvider::class, 'preparedStatements');
        $provider = $this->app->make(EloquentProvider::class);
        $this->assertNotSame([], $preparedStatements->getValue($provider));

        Event::dispatch($event);

        $this->assertTrue($stack->isEmpty());
        $this->assertSame([], $preparedStatements->getValue($provider));
        $this->assertSame([], new \ReflectionProperty(AgentBlame::class, 'tools')->getValue($agentBlame));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function provideAnOctaneOperationStartsWithoutStateOfThePreviousOneCases(): iterable
    {
        yield 'request' => ['Laravel\Octane\Events\RequestReceived'];

        yield 'task' => ['Laravel\Octane\Events\TaskReceived'];

        yield 'tick' => ['Laravel\Octane\Events\TickReceived'];
    }

    public function testTheBlameContextStackIsTheOneOfTheConfiguration(): void
    {
        $this->assertSame($this->app->make(Configuration::class)->getBlameContextStack(), $this->app->make(BlameContextStack::class));
    }

    public function testNothingIsAuditedWhenAuditingIsDisabled(): void
    {
        $this->app->make(Configuration::class)->disable();

        Post::create(['title' => 'First']);

        $this->assertSame([], $this->entries());
    }

    /**
     * Statements prepared by the provider: without batch INSERTs, those of the audit entries.
     */
    protected function writeOneByOne(Application $app): void
    {
        $app['config']->set('auditor.batch_size', 0);
    }

    protected function resolveAnImpersonator(Application $app): void
    {
        $app['config']->set('auditor.impersonator_resolver', static function (): User {
            $impersonator = new User(['email' => 'admin@example.com']);
            $impersonator->id = 1;

            return $impersonator;
        });
    }

    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true]]);
    }

    /**
     * @return list<Entry>
     */
    private function entries(): array
    {
        return array_values($this->app->make(Reader::class)->createQuery(Post::class)->execute());
    }
}
