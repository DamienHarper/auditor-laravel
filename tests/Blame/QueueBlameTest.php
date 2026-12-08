<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Blame;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use DH\Auditor\Configuration;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\User\User as AuditorUser;
use DH\AuditorLaravel\Blame\QueueBlame;
use DH\AuditorLaravel\Tests\Fixtures\Commands\ImportCommand;
use DH\AuditorLaravel\Tests\Fixtures\Jobs\CreatePost;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Log\Context\Repository as Context;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The changes made by a queued job are blamed on the job and on the user who dispatched it.
 *
 * @internal
 */
#[CoversClass(QueueBlame::class)]
final class QueueBlameTest extends TestCase
{
    use WithConsoleEvents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        DB::connection('testing')->getSchemaBuilder()->create('jobs', static function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        $this->app->make(Kernel::class)->registerCommand(new ImportCommand());
        $this->artisan('audit:schema:update')->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        DB::connection('testing')->getSchemaBuilder()->dropIfExists('jobs');
        DB::connection('testing')->getSchemaBuilder()->dropIfExists('posts_audit');
        $this->dropPostTable();
        parent::tearDown();
    }

    public function testAQueuedJobIsBlamedOnItsDispatcher(): void
    {
        $this->actingAs($this->user());
        CreatePost::dispatch('Queued')->onConnection('database');

        // the live Context is left as it is: the user only travels with the job
        $this->assertNull($this->app->make(Context::class)->getHidden(QueueBlame::CONTEXT_KEY));

        $this->work();

        $entry = $this->entries()[0];
        $this->assertSame('42', (string) $entry->userId);
        $this->assertSame('jane@example.com', $entry->username);
        $this->assertSame(User::class, $entry->userFqdn);
        $this->assertSame(['type' => 'queue', 'label' => CreatePost::class, 'data' => ['connection' => 'database', 'queue' => 'default']], $entry->via);
    }

    public function testTheUserOfTheCurrentContextIsTheDispatcher(): void
    {
        $stack = $this->app->make(BlameContextStack::class);
        $stack->run(
            new BlameContext('import', user: new AuditorUser('7', 'importer', 'App\Importer', new AuditorUser('1', 'admin'))),
            static function (): void {
                CreatePost::dispatch('Queued')->onConnection('database');
            },
        );

        $this->work();

        $entry = $this->entries()[0];
        $this->assertSame('7', (string) $entry->userId);
        $this->assertSame('importer', $entry->username);
        $this->assertSame('App\Importer', $entry->userFqdn);
        $this->assertSame(['id' => '1', 'username' => 'admin'], $entry->impersonator);
    }

    #[DefineEnvironment('withoutDispatcherBlame')]
    public function testTheDispatcherIsNotBlamedWhenTurnedOff(): void
    {
        $this->actingAs($this->user());
        CreatePost::dispatch('Queued')->onConnection('database');
        $this->assertStringNotContainsString('jane@example.com', $this->queuedPayload());
        $this->work();

        $entry = $this->entries()[0];
        $this->assertNull($entry->userId);
        $this->assertSame('queue', $entry->via['type'] ?? null);
    }

    public function testAJobDispatchedWithoutUserIsBlamedOnNobody(): void
    {
        CreatePost::dispatch('Queued')->onConnection('database');
        $this->work();

        $entry = $this->entries()[0];
        $this->assertNull($entry->userId);
        $this->assertSame('queue', $entry->via['type'] ?? null);
    }

    #[DefineEnvironment('withAnAnonymousBlameUser')]
    public function testAUserWithoutIdentifierNorNameIsNotQueued(): void
    {
        CreatePost::dispatch('Queued')->onConnection('database');

        $this->assertStringNotContainsString(QueueBlame::CONTEXT_KEY, $this->queuedPayload());
    }

    public function testTheEndOfAnotherJobDoesNotEndTheCurrentOne(): void
    {
        $queueBlame = $this->app->make(QueueBlame::class);
        $stack = $this->app->make(BlameContextStack::class);
        $current = $this->createStub(Job::class);
        $current->method('resolveName')->willReturn('App\Jobs\Current');

        $queueBlame->onJobProcessing(new JobProcessing('redis', $current), $this->app->make(Context::class));
        $queueBlame->onJobEnded(new JobProcessed('redis', $this->createStub(Job::class)));

        $this->assertSame('App\Jobs\Current', $stack->current()?->label);
        $queueBlame->onJobEnded(new JobProcessed('redis', $current));
        $this->assertTrue($stack->isEmpty());
    }

    public function testTheEndOfAnOuterJobEndsTheJobsStartedInIt(): void
    {
        $queueBlame = $this->app->make(QueueBlame::class);
        $context = $this->app->make(Context::class);
        $outer = $this->createStub(Job::class);
        $inner = $this->createStub(Job::class);

        $queueBlame->onJobProcessing(new JobProcessing('redis', $outer), $context);
        $queueBlame->onJobProcessing(new JobProcessing('redis', $inner), $context);
        $queueBlame->onJobEnded(new JobFailed('redis', $outer, new \RuntimeException()));

        $this->assertFalse($queueBlame->isProcessingJob());
        $this->assertTrue($this->app->make(BlameContextStack::class)->isEmpty());
    }

    public function testTheDispatcherIsBlamedInTheContextsOfTheJob(): void
    {
        $configuration = $this->app->make(Configuration::class);
        $userProvider = $configuration->getUserProvider();
        $this->actingAs($this->user());
        CreatePost::dispatch('Queued', withContext: true)->onConnection('database');
        $this->work();

        $entry = $this->entries()[0];
        $this->assertSame('42', (string) $entry->userId);
        $this->assertSame(['type' => 'import'], $entry->via);
        $this->assertSame($userProvider, $configuration->getUserProvider());
    }

    public function testAJobDispatchedByAJobHasTheSameDispatcher(): void
    {
        $this->actingAs($this->user());
        CreatePost::dispatch('First', dispatchAnother: true)->onConnection('database');
        $this->work();
        $this->work();

        $entries = $this->entries();
        $this->assertCount(2, $entries);
        $this->assertSame('42', (string) $entries[0]->userId);
        $this->assertSame('First (next)', $entries[0]->getDiffs()['title']['new'] ?? null);
    }

    public function testACommandCalledFromAJobKeepsTheDispatcherAndTheJobContext(): void
    {
        $this->actingAs($this->user());
        CreatePost::dispatch('Unused', command: 'app:import')->onConnection('database');
        $this->work();

        $entry = $this->entries()[0];
        $this->assertSame('42', (string) $entry->userId);
        $this->assertSame('queue', $entry->via['type'] ?? null);
    }

    public function testContextsLeftByAFailingJobAreDropped(): void
    {
        $stack = $this->app->make(BlameContextStack::class);
        $worker = new BlameContext('worker');
        $stack->push($worker);

        CreatePost::dispatch('Failing', fail: true)->onConnection('database');
        $this->work();

        $this->assertSame($worker, $stack->current());
        $stack->pop();
        $this->assertTrue($stack->isEmpty());
    }

    public function testASyncJobKeepsTheContextOfItsDispatcher(): void
    {
        $this->app->make(BlameContextStack::class)->run(
            new BlameContext('import'),
            static function (): void {
                CreatePost::dispatch('Sync')->onConnection('sync');
            },
        );

        $this->assertSame(['type' => 'import'], $this->entries()[0]->via);
    }

    public function testASyncJobDoesNotDropTheChangesOfTheTransactionThatDispatchedIt(): void
    {
        DB::connection('testing')->transaction(static function (): void {
            Post::create(['title' => 'Before']);
            CreatePost::dispatch('Sync')->onConnection('sync');
        });

        $this->assertCount(2, $this->entries());
    }

    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true]]);
        $app['config']->set('queue.connections.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
        $app['config']->set('queue.failed.driver', 'null');
    }

    protected function withoutDispatcherBlame(Application $app): void
    {
        $app['config']->set('auditor.blame_job_dispatcher', false);
    }

    protected function withAnAnonymousBlameUser(Application $app): void
    {
        $app['config']->set('auditor.user_provider', static fn (): AuditorUser => new AuditorUser(null, null, 'App\Robot'));
    }

    private function queuedPayload(): string
    {
        $payload = DB::connection('testing')->table('jobs')->value('payload');
        $this->assertIsString($payload);

        return $payload;
    }

    private function work(): void
    {
        // the worker runs without the user of the dispatching code
        $this->app['auth']->forgetGuards();
        $this->app->make('queue.worker')->runNextJob('database', 'default', new WorkerOptions(maxTries: 1));
    }

    private function user(): User
    {
        $user = new User(['email' => 'jane@example.com']);
        $user->id = 42;

        return $user;
    }

    /**
     * @return list<Entry>
     */
    private function entries(): array
    {
        return array_values($this->app->make(Reader::class)->createQuery(Post::class)->execute());
    }
}
