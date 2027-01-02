<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\Nested\AuditedComment;
use DH\AuditorLaravel\Tests\Fixtures\IgnoreDraftBody;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * The options of the Eloquent provider set in config/auditor.php.
 *
 * @internal
 */
#[CoversClass(AuditorServiceProvider::class)]
final class ProviderOptionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        $this->artisan('audit:schema:update')->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        $schema = DB::connection('testing')->getSchemaBuilder();
        $schema->dropIfExists('posts_audit');
        $schema->dropIfExists('comments_audit');
        $this->dropPostTable();
        parent::tearDown();
    }

    public function testOptionsAreOffByDefault(): void
    {
        $configuration = $this->providerConfiguration();

        $this->assertFalse($configuration->isFullSnapshotOnRemoveEnabled());
        $this->assertFalse($configuration->isSkipDisabledEntitiesEnabled());
        $this->assertNull($configuration->getIgnoredColumnsResolver());
        $this->assertTrue($configuration->isBatchSizeAuto(), 'Batch INSERTs unless something can read the ids.');
        $this->assertFalse($configuration->isCompressionEnabled());
    }

    public function testTheLaravelListenersDoNotStopTheBatchInserts(): void
    {
        $payloads = [];
        Event::listen(LifecycleEvent::class, static function (LifecycleEvent $event) use (&$payloads): void {
            $payloads[] = $event->getPayload();
        });

        // the bridge to the Laravel events runs before the auditor's subscriber, which writes the entries
        $this->assertSame(Configuration::AUTO_BATCH_SIZE, $this->app->make(EloquentProvider::class)->batchSize());

        DB::connection('testing')->transaction(static function (): void {
            Post::create(['title' => 'First', 'body' => 'One']);
            Post::create(['title' => 'Second', 'body' => 'Two']);
        });

        $this->assertSame(['Second', 'First'], \array_map(static fn (Entry $entry): mixed => $entry->getDiffs()['title']['new'] ?? null, $this->entries()));
        $this->assertCount(2, $payloads);
    }

    #[DefineEnvironment('batchInserts')]
    public function testTheEntriesOfATransactionAreWrittenInBatchesWithBatchSize(): void
    {
        $this->assertSame(500, $this->providerConfiguration()->getBatchSize());

        $payloads = $this->payloadsOfATransaction();

        $this->assertSame(['Second', 'First'], \array_map(static fn (Entry $entry): mixed => $entry->getDiffs()['title']['new'] ?? null, $this->entries()));
        // a buffered entry is not written yet when it is persisted: its payload gets no id
        $this->assertCount(2, $payloads);
        $this->assertSame([false, false], \array_map(static fn (array $payload): bool => \array_key_exists('id', $payload), $payloads));
    }

    #[DefineEnvironment('batchInserts')]
    public function testAChangeOutsideOfATransactionIsWrittenRightAwayWithBatchSize(): void
    {
        $payloads = [];
        $this->app->make(EventDispatcher::class)->addListener(LifecycleEvent::class, static function (LifecycleEvent $event) use (&$payloads): void {
            $payloads[] = $event->getPayload();
        }, -1_000_001);

        Post::create(['title' => 'Alone', 'body' => 'Auto-commit']);

        $this->assertSame(['Alone'], \array_map(static fn (Entry $entry): mixed => $entry->getDiffs()['title']['new'] ?? null, $this->entries()));
        $this->assertCount(1, $payloads);
        $this->assertArrayNotHasKey('id', $payloads[0]);
    }

    #[DefineEnvironment('writeOneByOne')]
    public function testEachEntryIsWrittenOnItsOwnWithoutBatchSize(): void
    {
        $this->assertSame(0, $this->app->make(EloquentProvider::class)->batchSize());
        $payloads = $this->payloadsOfATransaction();

        $this->assertCount(2, $payloads);
        $this->assertSame([true, true], \array_map(static fn (array $payload): bool => \array_key_exists('id', $payload), $payloads));
    }

    public function testAutoWritesEachEntryOnItsOwnForAListenerAfterTheAuditor(): void
    {
        // a listener of the auditor's dispatcher after its subscriber reads the id
        $payloads = $this->payloadsOfATransaction();

        $this->assertCount(2, $payloads);
        $this->assertSame([true, true], \array_map(static fn (array $payload): bool => \array_key_exists('id', $payload), $payloads));
    }

    #[TestWith([null, 'auto'])]
    #[TestWith(['', 'auto'])]
    #[TestWith(['auto', 'auto'])]
    #[TestWith([' AUTO ', 'auto'])]
    #[TestWith(['0', 0])]
    #[TestWith([' 250 ', 250])]
    #[TestWith(['0500', 500])]
    #[TestWith(['000', 0])]
    #[TestWith(['9223372036854775807', PHP_INT_MAX])]
    #[TestWith(['   ', 'auto'])]
    #[TestWith([100, 100])]
    #[TestWith([0, 0])]
    public function testTheBatchSizeIsReadFromTheEnvironment(mixed $value, int|string $expected): void
    {
        $this->app->make('config')->set('auditor.batch_size', $value);
        $this->app->forgetInstance(Configuration::class);

        $configuration = $this->providerConfiguration();
        $this->assertSame('auto' === $expected, $configuration->isBatchSizeAuto());
        $this->assertSame('auto' === $expected ? Configuration::AUTO_BATCH_SIZE : $expected, $configuration->getBatchSize());
    }

    #[TestWith(['-1'])]
    #[TestWith([-1])]
    #[TestWith(['abc'])]
    #[TestWith(['autos'])]
    #[TestWith(['1.5'])]
    #[TestWith(['+5'])]
    #[TestWith(['99999999999999999999'])]
    #[TestWith([2.0])]
    #[TestWith([true])]
    #[TestWith([[500]])]
    public function testAnInvalidBatchSizeIsRefused(mixed $value): void
    {
        $this->app->make('config')->set('auditor.batch_size', $value);
        $this->app->forgetInstance(Configuration::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "auditor.batch_size" option must be "auto" or an integer greater than or equal to 0.');

        $this->providerConfiguration();
    }

    #[TestWith(['true', true])]
    #[TestWith(['1', true])]
    #[TestWith(['false', false])]
    #[TestWith(['', false])]
    public function testCompressionIsReadFromTheEnvironment(string $value, bool $expected): void
    {
        $this->app->make('config')->set('auditor.compression', $value);
        $this->app->forgetInstance(Configuration::class);

        $this->assertSame($expected, $this->providerConfiguration()->isCompressionEnabled());
    }

    #[DefineEnvironment('recordFullSnapshots')]
    public function testARemovalRecordsTheLastStateWithFullSnapshotOnRemove(): void
    {
        $this->assertTrue($this->providerConfiguration()->isFullSnapshotOnRemoveEnabled());

        Post::create(['title' => 'Gone', 'body' => 'Last words'])->delete();

        $removal = $this->entries()[0];
        $this->assertSame('remove', $removal->type);
        $this->assertSame('Last words', $removal->getDiffs()['body']['old'] ?? null);
    }

    #[DefineEnvironment('resolveIgnoredColumns')]
    public function testTheIgnoredColumnsResolverDecidesPerModel(): void
    {
        $this->assertInstanceOf(IgnoreDraftBody::class, $this->providerConfiguration()->getIgnoredColumnsResolver());

        Post::create(['title' => 'Draft', 'body' => 'Secret']);
        Post::create(['title' => 'Published', 'body' => 'Public']);

        [$published, $draft] = $this->entries();
        $this->assertArrayNotHasKey('body', $draft->getDiffs());
        $this->assertSame('Public', $published->getDiffs()['body']['new'] ?? null);
    }

    #[DefineEnvironment('auditTheTitleOnly')]
    public function testOnlyTheAuditedColumnsAreRecorded(): void
    {
        Post::create(['title' => 'First', 'body' => 'Body'])->update(['body' => 'Changed']);

        $entries = $this->entries();
        $this->assertCount(1, $entries);
        $this->assertSame(['title'], array_keys($entries[0]->getDiffs()));
    }

    #[DefineEnvironment('skipTheDisabledPost')]
    public function testAModelDisabledByItsConfigurationHasNoAuditTableWithSkipDisabledEntities(): void
    {
        $schema = DB::connection('testing')->getSchemaBuilder();
        $this->assertFalse($schema->hasTable('posts_audit'));
        $this->assertTrue($schema->hasTable('comments_audit'));

        $this->artisan('audit:schema:update')
            ->expectsOutputToContain('comments_audit')
            ->doesntExpectOutputToContain('posts_audit')
            ->assertExitCode(0)
        ;
        $this->artisan('audit:clean', ['--force' => true])
            ->expectsOutputToContain('Cleaning 1 audit table')
            ->expectsOutputToContain('comments_audit')
            ->doesntExpectOutputToContain('posts_audit')
            ->assertExitCode(0)
        ;
        $this->artisan('audit:clean', ['--include' => [Post::class]])
            ->expectsOutput(\sprintf('Entity "%s" has no audit table.', Post::class))
            ->assertExitCode(1)
        ;
        $schema->create('comments', static function (Blueprint $table): void {
            $table->id();
            $table->text('body');
            $table->timestamps();
        });
        AuditedComment::create(['body' => 'Audited']);
        $this->get('/audit')
            ->assertOk()
            ->assertSee('data-dh-auditor-entity="'.e(AuditedComment::class).'"', false)
            ->assertDontSee('data-dh-auditor-entity="'.e(Post::class).'"', false)
        ;
        $schema->drop('comments');
    }

    #[TestWith(['ignored_columns', 'title'])]
    #[TestWith(['audited_columns', ['title', 42]])]
    public function testColumnListsOfAModelAreChecked(string $option, mixed $value): void
    {
        $this->app->make('config')->set('auditor.entities', [Post::class => [$option => $value]]);
        $this->app->forgetInstance(Configuration::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The "%s" option of model "%s" must be an array of column names.', $option, Post::class));

        $this->app->make(Configuration::class);
    }

    #[TestWith([['max_age' => 'P1Y', 'max_entries' => 100], true])]
    #[TestWith([['max_age' => null, 'max_entries' => null], true])]
    #[TestWith([['max_age' => '1 year'], false])]
    #[TestWith([['max_age' => 'P0D'], false])]
    #[TestWith([['max_age' => 365], false])]
    #[TestWith([['max_entries' => 0], false])]
    #[TestWith([['max_entries' => '1e2'], false])]
    #[TestWith([['max_entries' => '99999999999999999999'], false])]
    #[TestWith([['max_entries' => '-1'], false])]
    #[TestWith([['max_entries' => 1.5], false])]
    public function testTheRetentionOptionsOfAModelAreChecked(array $options, bool $valid): void
    {
        $this->app->make('config')->set('auditor.entities', [Post::class => $options]);
        $this->app->forgetInstance(Configuration::class);

        if (!$valid) {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage(\sprintf('The retention options of model "%s" are invalid: "max_age" must be an ISO 8601 duration greater than zero (such as "P12M"), "max_entries" a positive integer.', Post::class));
        }

        $this->assertArrayHasKey(Post::class, $this->app->make(Configuration::class)->getEntities());
    }

    /**
     * Environment values: digits for "max_entries", an empty string for "nothing".
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed> $expected
     */
    #[TestWith([['max_age' => 'P1Y', 'max_entries' => '100'], ['max_age' => 'P1Y', 'max_entries' => 100]])]
    #[TestWith([['max_entries' => '0100'], ['max_entries' => 100]])]
    #[TestWith([['max_age' => '', 'max_entries' => ''], ['max_age' => null, 'max_entries' => null]])]
    #[TestWith([['ignored_columns' => ['body']], ['ignored_columns' => ['body']]])]
    public function testTheRetentionOptionsOfAModelAreNormalized(array $options, array $expected): void
    {
        $this->app->make('config')->set('auditor.entities', [Post::class => $options]);
        $this->app->forgetInstance(Configuration::class);

        $entity = $this->app->make(Configuration::class)->getEntities()[Post::class];

        foreach ($expected as $option => $value) {
            $this->assertSame($value, $entity[$option] ?? null, $option);
        }

        $this->assertSame(\array_key_exists('max_entries', $expected), \array_key_exists('max_entries', $entity));
    }

    public function testColumnListsMayHaveKeys(): void
    {
        $this->app->make('config')->set('auditor.ignored_columns', [3 => 'updated_at']);
        $this->app->make('config')->set('auditor.entities', [Post::class => ['audited_columns' => array_diff(['body', 'title'], ['body'])]]);
        $this->app->forgetInstance(Configuration::class);

        $configuration = $this->app->make(Configuration::class);

        $this->assertSame([3 => 'updated_at'], $configuration->getIgnoredColumns());
        $this->assertSame([1 => 'title'], $configuration->getEntities()[Post::class]['audited_columns'] ?? null);
    }

    #[TestWith(['updated_at'])]
    #[TestWith([['updated_at', 42]])]
    public function testGlobalIgnoredColumnsAreChecked(mixed $value): void
    {
        $this->app->make('config')->set('auditor.ignored_columns', $value);
        $this->app->forgetInstance(Configuration::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "auditor.ignored_columns" option must be an array of column names.');

        $this->app->make(Configuration::class);
    }

    #[DefineEnvironment('skipEveryModel')]
    public function testCommandsTellWhenEveryModelIsSkipped(): void
    {
        $this->artisan('audit:schema:update')
            ->expectsOutput('Every configured entity is disabled and has no audit table (skip_disabled_entities). Nothing to do.')
            ->assertExitCode(0)
        ;
        $this->artisan('audit:clean')
            ->expectsOutput('Every configured entity is disabled and has no audit table (skip_disabled_entities). Nothing to clean.')
            ->assertExitCode(0)
        ;
    }

    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        // #[DefineEnvironment] runs first: keep the models it sets
        if ([] === $app['config']->get('auditor.entities', [])) {
            $app['config']->set('auditor.entities', [Post::class => ['enabled' => true]]);
        }
    }

    protected function recordFullSnapshots(Application $app): void
    {
        $app['config']->set('auditor.full_snapshot_on_remove', 'true');
    }

    protected function batchInserts(Application $app): void
    {
        $app['config']->set('auditor.batch_size', '500');
    }

    protected function writeOneByOne(Application $app): void
    {
        $app['config']->set('auditor.batch_size', '0');
    }

    protected function resolveIgnoredColumns(Application $app): void
    {
        $app['config']->set('auditor.ignored_columns_resolver', IgnoreDraftBody::class);
    }

    protected function auditTheTitleOnly(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['audited_columns' => ['title']]]);
    }

    protected function skipTheDisabledPost(Application $app): void
    {
        $app['config']->set('auditor.skip_disabled_entities', '1');
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => false], AuditedComment::class => []]);
        $app['config']->set('auditor.viewer', ['enabled' => true, 'middleware' => []]);
    }

    protected function skipEveryModel(Application $app): void
    {
        $app['config']->set('auditor.skip_disabled_entities', true);
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => false]]);
    }

    /**
     * The LifecycleEvent payloads of a transaction that creates two posts, as a listener of the auditor dispatcher
     * running after the entries are persisted reads them (Laravel listeners run before, so never see an id).
     *
     * @return list<array<string, mixed>>
     */
    private function payloadsOfATransaction(): array
    {
        $events = [];
        $this->app->make(EventDispatcher::class)->addListener(LifecycleEvent::class, static function (LifecycleEvent $event) use (&$events): void {
            $events[] = $event;
        }, -1_000_001);

        DB::connection('testing')->transaction(static function (): void {
            Post::create(['title' => 'First', 'body' => 'One']);
            Post::create(['title' => 'Second', 'body' => 'Two']);
        });

        return \array_map(static fn (LifecycleEvent $event): array => $event->getPayload(), $events);
    }

    private function providerConfiguration(): Configuration
    {
        return $this->app->make(Configuration::class);
    }

    /**
     * @return list<Entry>
     */
    private function entries(): array
    {
        return array_values($this->app->make(Reader::class)->createQuery(Post::class)->execute());
    }
}
