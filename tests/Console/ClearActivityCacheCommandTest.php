<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Console;

use DH\AuditorLaravel\Console\ClearActivityCacheCommand;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\TestCase;
use DH\AuditorLaravel\Viewer\ActivityGraphProvider;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(ClearActivityCacheCommand::class)]
#[DefineEnvironment('cacheInTheArrayStore')]
final class ClearActivityCacheCommandTest extends TestCase
{
    public function testClearsTheWholeCache(): void
    {
        $graph = $this->graph();
        $graph->getActionCount(Post::class, static fn (): int => 1);
        $graph->getActionCount('App\Models\Other', static fn (): int => 1);

        $this->artisan('audit:cache:clear')->expectsOutputToContain('The viewer cache is cleared.')->assertExitCode(0);

        $this->assertSame(2, $graph->getActionCount(Post::class, static fn (): int => 2));
        $this->assertSame(2, $graph->getActionCount('App\Models\Other', static fn (): int => 2));
    }

    public function testClearsTheCacheOfAModel(): void
    {
        $graph = $this->graph();
        $graph->getActionCount(Post::class, static fn (): int => 1);
        $graph->getActionCount('App\Models\Other', static fn (): int => 1);

        $this->artisan('audit:cache:clear', ['--entity' => '\\'.Post::class])
            ->expectsOutputToContain('The viewer cache of '.Post::class.' is cleared.')
            ->assertExitCode(0)
        ;

        $this->assertSame(2, $graph->getActionCount(Post::class, static fn (): int => 2));
        $this->assertSame(1, $graph->getActionCount('App\Models\Other', static fn (): int => 2), 'The other models keep their cache.');
    }

    #[DefineEnvironment('cacheInAStoreWithoutTags')]
    public function testAStoreWithoutTagsOnlyClearsAModel(): void
    {
        $this->artisan('audit:cache:clear')
            ->expectsOutputToContain('The cache store does not support tags: clear the cache of a model with --entity.')
            ->assertExitCode(0)
        ;
        $this->artisan('audit:cache:clear', ['--entity' => Post::class])->expectsOutputToContain('is cleared.')->assertExitCode(0);
    }

    #[DefineEnvironment('disableTheCache')]
    public function testWarnsWhenTheCacheIsDisabled(): void
    {
        $this->assertFalse($this->graph()->isCacheAvailable());
        $this->artisan('audit:cache:clear')->expectsOutputToContain('The viewer cache is disabled.')->assertExitCode(0);
    }

    #[DefineEnvironment('disableTheGraph')]
    public function testClearsTheCacheWithoutTheGraph(): void
    {
        $graph = $this->graph();
        $this->assertFalse($graph->enabled);
        $graph->getActionCount(Post::class, static fn (): int => 1);
        $this->assertSame(1, $graph->getActionCount(Post::class, static fn (): int => 2), 'The counts are cached without the graph.');

        $this->artisan('audit:cache:clear')->expectsOutputToContain('The viewer cache is cleared.')->assertExitCode(0);

        $this->assertSame(2, $graph->getActionCount(Post::class, static fn (): int => 2));
    }

    protected function cacheInTheArrayStore(Application $app): void
    {
        $app['config']->set('cache.default', 'file');
        $app['config']->set('auditor.viewer.cache', ['store' => 'array', 'ttl' => '60']);
    }

    protected function cacheInAStoreWithoutTags(Application $app): void
    {
        $app['config']->set('auditor.viewer.cache.store', 'file');
    }

    protected function disableTheCache(Application $app): void
    {
        $app['config']->set('auditor.viewer.cache', 'false');
    }

    protected function disableTheGraph(Application $app): void
    {
        $app['config']->set('auditor.viewer.activity_graph', false);
    }

    private function graph(): ActivityGraphProvider
    {
        $graph = $this->app->make(ActivityGraphProvider::class);
        $this->assertInstanceOf(ActivityGraphProvider::class, $graph);

        return $graph;
    }
}
