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
