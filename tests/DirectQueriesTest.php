<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests;

use DH\Auditor\Auditor;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\DirectQueryOutcome;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\UnauditableQueryException;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Logging\ChannelLogger;
use DH\AuditorLaravel\Testing\InteractsWithAudits;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Monolog\Handler\TestHandler;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The "direct_queries" options: the queries that change audited models without their events.
 *
 * @internal
 */
#[CoversClass(AuditorServiceProvider::class)]
#[CoversClass(ChannelLogger::class)]
#[DefineEnvironment('logToMemory')]
final class DirectQueriesTest extends TestCase
{
    use DatabaseTruncation {
        truncateTablesForAllConnections as private truncateTables;
    }
    use InteractsWithAudits;

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        $this->artisan('audit:schema:update')->assertExitCode(0);
        Post::create(['title' => 'First', 'body' => 'secret']);
        Post::create(['title' => 'Second', 'body' => 'secret']);
        Event::listen(function (MessageLogged $message): void {
            $this->logged[] = $message;
        });
    }

    protected function tearDown(): void
    {
        DB::connection('testing')->getSchemaBuilder()->dropIfExists('posts_audit');
        $this->dropPostTable();
        parent::tearDown();
    }

    public function testNothingIsLookedAtByDefault(): void
    {
        $events = $this->directQueryEvents();
        Post::query()->update(['title' => 'Query']);

        $this->assertAuditCount(0, Post::class, type: 'update');
        $this->assertSame([], $this->logged);
        $this->assertCount(0, $events);
        $configuration = $this->configuration();
        $this->assertSame([Configuration::DIRECT_QUERIES_IGNORE, 1_000, Configuration::DIRECT_QUERIES_UNSUPPORTED_THROW], [$configuration->getDirectQueries(), $configuration->getDirectQueriesMaxRows(), $configuration->getDirectQueriesUnsupported()]);
    }

    #[DefineEnvironment('warn')]
    public function testADirectQueryIsReported(): void
    {
        $events = $this->directQueryEvents();
        DB::table('posts')->where('body', 'secret')->update(['title' => 'Query']);

        $this->assertAuditCount(0, Post::class, type: 'update');
        $this->assertCount(1, $this->logged);
        $this->assertSame('warning', $this->logged[0]->level);
        $this->assertStringStartsWith('A direct UPDATE statement on "posts" changed rows of '.Post::class.' without model event', $this->logged[0]->message, 'The placeholders are replaced, whatever the channel.');
        $this->assertSame(2, $this->logged[0]->context['rows']);
        $this->assertStringNotContainsString('secret', serialize($this->logged[0]->context));
        $this->assertSame([DirectQueryOutcome::Reported], array_column($events->getArrayCopy(), 'outcome'));
    }

    #[DefineEnvironment('warn')]
    #[DefineEnvironment('useAChannel')]
    public function testTheWarningsHaveTheirChannel(): void
    {
        Post::query()->update(['title' => 'Query']);

        $this->assertCount(1, $this->records('direct'));
        $this->assertCount(0, $this->records('memory'));
    }

    /**
     * Under Octane, each request has its own container.
     */
    #[DefineEnvironment('warn')]
    public function testTheChannelIsTheOneOfTheCurrentContainer(): void
    {
        $sandbox = clone $this->app;
        $sandbox->instance('log', new LogManager($sandbox));

        try {
            Container::setInstance($sandbox);
            Post::query()->update(['title' => 'Query']);
        } finally {
            Container::setInstance($this->app);
        }

        $this->assertCount(0, $this->records('memory'));
        $handler = $sandbox->make('log')->channel('memory')->getLogger()->getHandlers()[0];
        $this->assertInstanceOf(TestHandler::class, $handler);
        $this->assertCount(1, $handler->getRecords());
    }

    #[DefineEnvironment('audit')]
    public function testADirectQueryIsAudited(): void
    {
        $events = $this->directQueryEvents();
        Post::query()->update(['title' => 'Query']);
        DB::delete('DELETE FROM posts WHERE id = 2');

        $this->assertAuditFieldChanged(Post::class, 'title', 'First', 'Query', id: 1);
        $this->assertAuditFieldChanged(Post::class, 'title', 'Second', 'Query', id: 2);
        $this->assertAuditCount(1, Post::class, 2, 'remove');
        $this->assertTrue($this->getAuditEntries(Post::class, 1, 'update')[0]->isDirect());
        $this->assertFalse($this->getAuditEntries(Post::class, 1, 'insert')[0]->isDirect());
        $this->assertSame([], $this->logged);
        $this->assertSame([[DirectQueryOutcome::Audited, 2], [DirectQueryOutcome::Audited, 1]], \array_map(static fn (DirectQueryEvent $event): array => [$event->outcome, $event->changes], $events->getArrayCopy()));
    }

    #[DefineEnvironment('audit')]
    public function testADirectInsertIsAudited(): void
    {
        $events = $this->directQueryEvents();
        Post::query()->insert([['title' => 'Third', 'body' => 'b'], ['title' => 'Fourth', 'body' => 'b']]);
        $id = DB::table('posts')->insertGetId(['title' => 'Fifth', 'body' => 'b']);

        $this->assertSame(5, $id);
        $this->assertAuditFieldChanged(Post::class, 'title', null, 'Third', id: 3);
        $this->assertAuditFieldChanged(Post::class, 'title', null, 'Fourth', id: 4);
        $this->assertAuditFieldChanged(Post::class, 'title', null, 'Fifth', id: 5);
        $this->assertTrue($this->getAuditEntries(Post::class, 5, 'insert')[0]->isDirect());
        $this->assertSame([[DirectQueryOutcome::Audited, 2], [DirectQueryOutcome::Audited, 1]], \array_map(static fn (DirectQueryEvent $event): array => [$event->outcome, $event->changes], $events->getArrayCopy()));
    }

    #[DefineEnvironment('audit')]
    public function testAnUpsertIsRefused(): void
    {
        try {
            Post::query()->upsert([['id' => 1, 'title' => 'Upsert', 'body' => 'b']], ['id'], ['title']);
            $this->fail('It could update the row.');
        } catch (UnauditableQueryException) {
            $this->assertSame('First', Post::query()->find(1)?->title);
        }
    }

    #[DefineEnvironment('audit')]
    #[DefineEnvironment('oneRow')]
    public function testAQueryThatCannotBeAuditedIsRefused(): void
    {
        try {
            Post::query()->update(['title' => 'Query']);
            $this->fail('Two rows, one allowed.');
        } catch (\Exception $exception) {
            $this->assertInstanceOf(UnauditableQueryException::class, $exception->getPrevious());
        }

        $this->assertSame(['First', 'Second'], Post::query()->orderBy('id')->pluck('title')->all());
    }

    #[DefineEnvironment('audit')]
    #[DefineEnvironment('oneRow')]
    #[DefineEnvironment('logUnsupported')]
    public function testAQueryThatCannotBeAuditedRunsWithLog(): void
    {
        Post::query()->update(['title' => 'Query']);

        $this->assertSame(['Query', 'Query'], Post::query()->pluck('title')->all());
        $this->assertAuditCount(0, Post::class, type: 'update');
        $this->assertCount(1, $this->logged);
        $this->assertStringContainsString('could not be audited (', $this->logged[0]->message);
    }

    #[DefineEnvironment('auditThePosts')]
    public function testAModelHasItsOwnMode(): void
    {
        $this->assertSame(Configuration::DIRECT_QUERIES_IGNORE, $this->configuration()->getDirectQueries());
        Post::query()->update(['title' => 'Query']);

        $this->assertAuditCount(2, Post::class, type: 'update');
    }

    #[DefineEnvironment('audit')]
    public function testTheTablesAreTruncatedAsInTheDocumentation(): void
    {
        $events = $this->directQueryEvents();
        $this->truncateTablesForAllConnections();

        $this->assertCount(0, $events);
        $this->assertSame(0, Post::query()->count());
        $this->assertAuditCount(0, Post::class);
        $this->assertTrue($this->app->make(Auditor::class)->getConfiguration()->enabled);
    }

    #[TestWith(['Audit ', '0500', ' LOG', 'audit', 500, 'log'])]
    #[TestWith([false, 5, null, 'ignore', 5, 'throw'])]
    #[TestWith(['', '', '', 'ignore', 1_000, 'throw'])]
    #[TestWith([null, null, 'throw', 'ignore', 1_000, 'throw'])]
    public function testValuesReadFromTheEnvironment(mixed $mode, mixed $maxRows, mixed $unsupported, string $expectedMode, int $expectedMaxRows, string $expectedUnsupported): void
    {
        config()->set(['auditor.direct_queries' => $mode, 'auditor.direct_queries_max_rows' => $maxRows, 'auditor.direct_queries_unsupported' => $unsupported]);
        $this->app->forgetInstance(Configuration::class);

        $configuration = $this->configuration();
        $this->assertSame($expectedMode, $configuration->getDirectQueries());
        $this->assertSame($expectedMaxRows, $configuration->getDirectQueriesMaxRows());
        $this->assertSame($expectedUnsupported, $configuration->getDirectQueriesUnsupported());
    }

    #[TestWith(['direct_queries', 'yes', '"auditor.direct_queries" option must be "ignore", "warn", "audit" or null'])]
    #[TestWith(['direct_queries', true, '"auditor.direct_queries" option must be'])]
    #[TestWith(['direct_queries_max_rows', 0, '"auditor.direct_queries_max_rows" option must be an integer'])]
    #[TestWith(['direct_queries_max_rows', '0', '"auditor.direct_queries_max_rows" option must be an integer'])]
    #[TestWith(['direct_queries_max_rows', '1e3', '"auditor.direct_queries_max_rows" option must be an integer'])]
    #[TestWith(['direct_queries_max_rows', '99999999999999999999', '"auditor.direct_queries_max_rows" option must be an integer'])]
    #[TestWith(['direct_queries_max_rows', false, '"auditor.direct_queries_max_rows" option must be an integer'])]
    #[TestWith(['direct_queries_unsupported', 'ignore', '"auditor.direct_queries_unsupported" option must be "throw" or "log"'])]
    #[TestWith(['direct_queries_unsupported', false, '"auditor.direct_queries_unsupported" option must be "throw" or "log"'])]
    #[TestWith(['direct_queries_log_channel', ['a'], '"auditor.direct_queries_log_channel" option must be the name of a channel'])]
    #[TestWith(['entities', [Post::class => ['direct_queries' => 'log']], '"direct_queries" option of model "'.Post::class.'" must be "ignore", "warn", "audit" or null'])]
    public function testAnotherValueIsRefused(string $option, mixed $value, string $message): void
    {
        config()->set('auditor.'.$option, $value);
        $this->app->forgetInstance(Configuration::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        AuditorServiceProvider::directQueriesOptions(config('auditor'));
        $this->configuration();
    }

    /**
     * The code of docs/testing.md.
     */
    protected function truncateTablesForAllConnections(): void
    {
        $configuration = app(Auditor::class)->getConfiguration();
        $configuration->disable();

        try {
            $this->truncateTables();
        } finally {
            $configuration->enable();
        }
    }

    /**
     * Calls the trait itself: nothing to truncate before the tables of the test are created.
     */
    #[\Override]
    protected function setUpTraits(): array
    {
        return [];
    }

    protected function logToMemory(Application $app): void
    {
        $channel = ['driver' => 'monolog', 'handler' => TestHandler::class];
        $app['config']->set('logging.channels.memory', $channel);
        $app['config']->set('logging.channels.direct', $channel);
        $app['config']->set('logging.default', 'memory');
        $app['config']->set('auditor.discover', []);
        $app['config']->set('auditor.entities', [Post::class => []]);
    }

    protected function warn(mixed $app): void
    {
        $app['config']->set('auditor.direct_queries', 'warn');
    }

    protected function audit(mixed $app): void
    {
        $app['config']->set('auditor.direct_queries', 'audit');
    }

    protected function auditThePosts(mixed $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['direct_queries' => 'AUDIT']]);
    }

    protected function oneRow(mixed $app): void
    {
        $app['config']->set('auditor.direct_queries_max_rows', 1);
    }

    protected function logUnsupported(mixed $app): void
    {
        $app['config']->set('auditor.direct_queries_unsupported', 'log');
    }

    protected function useAChannel(mixed $app): void
    {
        $app['config']->set('auditor.direct_queries_log_channel', 'direct');
    }

    /**
     * @return \ArrayObject<int, DirectQueryEvent>
     */
    private function directQueryEvents(): \ArrayObject
    {
        $events = new \ArrayObject();
        Event::listen(static function (DirectQueryEvent $event) use ($events): void {
            $events->append($event);
        });

        return $events;
    }

    /**
     * @return array<mixed>
     */
    private function records(string $channel): array
    {
        $handler = $this->app->make('log')->channel($channel)->getLogger()->getHandlers()[0];
        $this->assertInstanceOf(TestHandler::class, $handler);

        return $handler->getRecords();
    }

    private function configuration(): Configuration
    {
        $configuration = $this->app->make(Configuration::class);
        $this->app->make(EloquentProvider::class);

        return $configuration;
    }
}
