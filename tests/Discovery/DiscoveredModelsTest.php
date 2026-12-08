<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Discovery;

use DH\Auditor\Provider\Eloquent\Configuration as EloquentProviderConfiguration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Console\CacheModelsCommand;
use DH\AuditorLaravel\Console\ClearModelsCommand;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\AuditedArticle;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\DisabledArticle;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\Nested\AuditedComment;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\Order;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Support\ServiceProvider;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The models found with #[Auditable] are audited without being listed, and "auditor:cache" keeps the list.
 *
 * @internal
 */
#[CoversClass(AuditorServiceProvider::class)]
#[CoversClass(CacheModelsCommand::class)]
#[CoversClass(ClearModelsCommand::class)]
final class DiscoveredModelsTest extends TestCase
{
    protected function tearDown(): void
    {
        @unlink(AuditorServiceProvider::discoveredModelsCachePath($this->app));
        parent::tearDown();
    }

    public function testDiscoveredModelsAreAddedToTheEntities(): void
    {
        $entities = $this->entities();

        $this->assertSame(
            [Post::class, AuditedArticle::class, DisabledArticle::class, AuditedComment::class, Order::class],
            array_keys($entities),
        );
        // A listed model keeps its options, the attributes of every model are read
        $this->assertContains('body', $entities[AuditedArticle::class]['ignored_columns']);
        $this->assertTrue($entities[AuditedComment::class]['enabled']);
        $this->assertFalse($entities[DisabledArticle::class]['enabled']);
    }

    public function testNoDiscoveryWithoutDirectory(): void
    {
        $this->app->make('config')->set('auditor.discover', []);

        $this->assertSame([Post::class, AuditedArticle::class], array_keys($this->entities()));
    }

    public function testCachedModelsAreUsedInsteadOfTheDirectories(): void
    {
        $this->artisan('auditor:cache')
            ->expectsOutputToContain('4 auditable models cached.')
            ->assertExitCode(0)
        ;
        $this->assertFileExists(AuditorServiceProvider::discoveredModelsCachePath($this->app));

        $this->app->make('config')->set('auditor.discover', []);
        $this->assertSame(
            [Post::class, AuditedArticle::class, DisabledArticle::class, AuditedComment::class, Order::class],
            array_keys($this->entities()),
        );

        $this->artisan('auditor:clear')->assertExitCode(0);
        $this->assertFileDoesNotExist(AuditorServiceProvider::discoveredModelsCachePath($this->app));
        $this->assertSame([Post::class, AuditedArticle::class], array_keys($this->entities()));
    }

    public function testOptimizeCachesTheModels(): void
    {
        $this->assertContains('auditor:cache', ServiceProvider::$optimizeCommands);
        $this->assertContains('auditor:clear', ServiceProvider::$optimizeClearCommands);
    }

    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('auditor.discover', [__DIR__.'/../Fixtures/Discovery']);
        $app['config']->set('auditor.entities', [
            Post::class => ['enabled' => true],
            AuditedArticle::class => ['ignored_columns' => ['body']],
        ]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function entities(): array
    {
        // A configuration built from the current options; the provider reads the attributes of its models
        $this->app->forgetInstance(EloquentProviderConfiguration::class);
        $configuration = $this->app->make(EloquentProviderConfiguration::class);
        new EloquentProvider($configuration);

        return $configuration->getEntities();
    }
}
