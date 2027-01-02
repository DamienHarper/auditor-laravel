<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Viewer;

use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\TestCase;
use DH\AuditorLaravel\Viewer\ActivityGraphProvider;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(ActivityGraphProvider::class)]
#[DefineEnvironment('auditThePosts')]
final class ActivityGraphProviderTest extends TestCase
{
    private ?string $directory = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        $this->artisan('audit:schema:update')->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        $this->app->make('db')->connection('testing')->getSchemaBuilder()->dropIfExists('posts_audit');
        $this->dropPostTable();
        if (null !== $this->directory) {
            new Filesystem()->deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    public function testCountsTheActionsOfEachDay(): void
    {
        Post::create(['title' => 'First']);
        Post::create(['title' => 'Second']);
        $graph = new ActivityGraphProvider(7, 'bottom', 300);

        $data = $graph->getActivityDataWithRaw(Post::class, $this->reader());

        $this->assertCount(7, $data['raw']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 2], $data['raw']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 100], $data['normalized']);
        $this->assertSame(date('Y-m-d'), $data['dates'][6]);
        $this->assertSame($data['normalized'], $graph->getActivityData(Post::class, $this->reader()));
        $this->assertFalse($graph->isCacheAvailable());
        $this->assertFalse($graph->clearCache(), 'Nothing to clear without cache.');
    }

    public function testKeepsTheDataInTheCache(): void
    {
        $cache = new Repository(new ArrayStore());
        $graph = new ActivityGraphProvider(7, 'bottom', 300, $cache);
        Post::create(['title' => 'First']);

        $this->assertSame(1, $graph->getActivityDataWithRaw(Post::class, $this->reader())['raw'][6]);
        Post::create(['title' => 'Second']);
        $this->assertSame(1, $graph->getActivityDataWithRaw(Post::class, $this->reader())['raw'][6], 'Read from the cache.');
        $this->assertSame(3, $graph->getActionCount(Post::class, static fn (): int => 3));
        $this->assertSame(3, $graph->getActionCount(Post::class, static fn (): int => 4), 'Read from the cache.');

        $this->assertTrue($graph->clearCache(Post::class));
        $this->assertSame(2, $graph->getActivityDataWithRaw(Post::class, $this->reader())['raw'][6]);
        $this->assertSame(4, $graph->getActionCount(Post::class, static fn (): int => 4));

        $this->assertTrue($graph->clearCache(), 'The array store has tags.');
        $this->assertSame(5, $graph->getActionCount(Post::class, static fn (): int => 5));
    }

    public function testCachedDataOfAnotherNumberOfDaysIsComputedAgain(): void
    {
        $cache = new Repository(new ArrayStore());
        Post::create(['title' => 'First']);

        $this->assertCount(7, new ActivityGraphProvider(7, 'bottom', 300, $cache)->getActivityDataWithRaw(Post::class, $this->reader())['dates']);
        $this->assertCount(3, new ActivityGraphProvider(3, 'bottom', 300, $cache)->getActivityDataWithRaw(Post::class, $this->reader())['dates']);
    }

    public function testCachedDataThatNoLongerEndsTodayIsComputedAgain(): void
    {
        $cache = new Repository(new ArrayStore());
        $graph = new ActivityGraphProvider(2, 'bottom', 300, $cache);
        $graph->getActivityDataWithRaw(Post::class, $this->reader());

        $key = 'dh_auditor.activity.v4.'.md5(Post::class);
        $cache->tags([ActivityGraphProvider::CACHE_TAG])->put($key, ['normalized' => [0, 0], 'raw' => [0, 0], 'dates' => ['2000-01-01', '2000-01-02']], 300);

        $this->assertSame(date('Y-m-d'), $graph->getActivityDataWithRaw(Post::class, $this->reader())['dates'][1]);
    }

    public function testComputesAgainAValueThatIsNotValid(): void
    {
        $graph = new ActivityGraphProvider(7, 'bottom', 300, new Repository(new ArrayStore()));

        $this->assertSame('old', $graph->remember('key', static fn (): string => 'old'));
        $this->assertSame('old', $graph->remember('key', static fn (): string => 'new'));
        $this->assertSame('new', $graph->remember('key', static fn (): string => 'new', static fn (mixed $value): bool => 'old' !== $value));
    }

    public function testWithoutTagsOnlyTheCacheOfAModelIsCleared(): void
    {
        $this->directory = sys_get_temp_dir().'/auditor-cache-'.bin2hex(random_bytes(4));
        $graph = new ActivityGraphProvider(7, 'bottom', 300, new Repository(new FileStore(new Filesystem(), $this->directory)));

        $this->assertSame(1, $graph->getActionCount(Post::class, static fn (): int => 1));
        $this->assertSame(1, $graph->getActionCount(Post::class, static fn (): int => 2), 'Read from the cache.');
        $this->assertFalse($graph->clearCache());
        $this->assertTrue($graph->clearCache(Post::class));
        $this->assertSame(2, $graph->getActionCount(Post::class, static fn (): int => 2));
    }

    public function testFilterOptionsAreCachedAndClearedWithTheirModel(): void
    {
        $graph = new ActivityGraphProvider(7, 'bottom', 300, new Repository(new ArrayStore()));
        $calls = 0;
        $compute = static function () use (&$calls): array {
            return ['calls' => ++$calls];
        };

        $this->assertSame(['calls' => 1], $graph->getFilterOptions(Post::class, $compute));
        $this->assertSame(['calls' => 1], $graph->getFilterOptions(Post::class, $compute), 'Read from the cache.');
        $this->assertSame(['calls' => 2], $graph->getFilterOptions('App\Models\Comment', $compute), 'One entry per model.');

        $this->assertTrue($graph->clearCache(Post::class));
        $this->assertSame(['calls' => 3], $graph->getFilterOptions(Post::class, $compute));
        $this->assertSame(['calls' => 2], $graph->getFilterOptions('App\Models\Comment', $compute), 'The other models keep theirs.');
    }

    public function testFilteredActionCountsAreCachedPerFiltersAndClearedWithTheirModel(): void
    {
        $calls = 0;
        $count = static function () use (&$calls): int {
            return ++$calls;
        };

        $this->assertSame(1, new ActivityGraphProvider(7, 'bottom', 300)->getFilteredActionCount(Post::class, ['type' => 'update'], $count), 'Computed when the cache is off.');
        $this->assertSame(2, new ActivityGraphProvider(7, 'bottom', 300)->getFilteredActionCount(Post::class, ['type' => 'update'], $count), 'Every time.');
        $calls = 0;

        // without tags: the whole cache cannot be cleared, a model can
        $this->directory = sys_get_temp_dir().'/auditor-cache-'.bin2hex(random_bytes(4));
        foreach (['tags' => new ArrayStore(), 'no tags' => new FileStore(new Filesystem(), $this->directory)] as $store => $cache) {
            $graph = new ActivityGraphProvider(7, 'bottom', 300, new Repository($cache));
            $calls = 0;

            $this->assertSame(1, $graph->getFilteredActionCount(Post::class, ['type' => 'update', 'user' => '1'], $count), $store);
            $this->assertSame(1, $graph->getFilteredActionCount(Post::class, ['user' => '1', 'type' => 'update'], $count), $store.': the order of the filters does not matter.');
            $this->assertSame(2, $graph->getFilteredActionCount(Post::class, ['type' => 'insert'], $count), $store.': one entry per filters.');
            $this->assertSame(3, $graph->getFilteredActionCount('App\Models\Comment', ['type' => 'update', 'user' => '1'], $count), $store.': and per model.');

            $this->assertTrue($graph->clearCache(Post::class));
            $this->assertSame(4, $graph->getFilteredActionCount(Post::class, ['type' => 'update', 'user' => '1'], $count), $store.': cleared with its model.');
            $this->assertSame(4, $graph->getFilteredActionCount(Post::class, ['type' => 'update', 'user' => '1'], $count), $store.': then cached again.');
            $this->assertSame(3, $graph->getFilteredActionCount('App\Models\Comment', ['type' => 'update', 'user' => '1'], $count), $store.': the other models keep theirs.');
        }

        $graph = new ActivityGraphProvider(7, 'bottom', 300, new Repository(new ArrayStore()));
        $calls = 0;
        $this->assertSame(1, $graph->getFilteredActionCount(Post::class, ['type' => 'update'], $count));
        $this->assertTrue($graph->clearCache());
        $this->assertSame(2, $graph->getFilteredActionCount(Post::class, ['type' => 'update'], $count), 'And with the whole cache.');
    }

    public function testAValueOfSeveralModelsIsClearedWithAnyOfThem(): void
    {
        $graph = new ActivityGraphProvider(7, 'bottom', 300, new Repository(new ArrayStore()));
        $calls = 0;
        $authors = static function () use ($graph, &$calls): int {
            return $graph->rememberPerDatabase('authors.', Post::class.'#1', [Post::class, 'App\Models\Comment'], static function () use (&$calls): int {
                return ++$calls;
            });
        };

        $this->assertSame(1, $authors());
        $this->assertSame(1, $authors(), 'Read from the cache.');
        $this->assertTrue($graph->clearCache('App\Models\Comment'));
        $this->assertSame(2, $authors(), 'The attached models too.');
        $this->assertTrue($graph->clearCache(Post::class));
        $this->assertSame(3, $authors());
    }

    public function testTheGenerationsAreReadWithinTheLimitsOfDynamoDb(): void
    {
        $store = $this->createMock(Store::class);
        $read = [];
        $store->expects($this->exactly(2))->method('many')->willReturnCallback(static function (array $keys) use (&$read): array {
            $read[] = \count($keys);

            return array_fill_keys($keys, 'generation');
        });
        $entities = \array_map(static fn (int $i): string => 'App\Models\Model'.$i, range(1, 120));

        $graph = new ActivityGraphProvider(7, 'bottom', 300, new Repository($store));
        $this->assertSame(1, $graph->rememberPerDatabase('authors.', 'subject', [...$entities, ...$entities], static fn (): int => 1));
        $this->assertSame([100, 20], $read, 'Each key once, 100 at a time.');
    }

    public function testEachValueHasItsOwnLifetime(): void
    {
        $graph = new ActivityGraphProvider(7, 'bottom', 300, new Repository(new ArrayStore()));
        $this->assertSame(1, $graph->getActionCount(Post::class, static fn (): int => 1));
        $this->travel(200)->seconds();
        $this->assertSame([1], $graph->getFilterOptions(Post::class, static fn (): array => [1]));
        $this->travel(200)->seconds();

        $this->assertSame(2, $graph->getActionCount(Post::class, static fn (): int => 2), 'Expired.');
        $this->assertSame([1], $graph->getFilterOptions(Post::class, static fn (): array => [2]), 'Cached 200 seconds ago.');
    }

    #[DefineEnvironment('scopeTheReads')]
    public function testAReadScopeBypassesTheCache(): void
    {
        $graph = new ActivityGraphProvider(7, 'bottom', 300, new Repository(new ArrayStore()));
        Post::create(['title' => 'First']);

        $this->assertSame(1, $graph->getActivityDataWithRaw(Post::class, $this->reader())['raw'][6]);
        Post::create(['title' => 'Second']);
        $this->assertSame(2, $graph->getActivityDataWithRaw(Post::class, $this->reader())['raw'][6], 'The counts of a read scope are not shared.');
    }

    protected function auditThePosts(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => []]);
    }

    protected function scopeTheReads(Application $app): void
    {
        $app['config']->set('auditor.read_scope', static function (): void {});
    }

    private function reader(): Reader
    {
        return $this->app->make(Reader::class);
    }
}
