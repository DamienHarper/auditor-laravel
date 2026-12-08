<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests;

use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Support\ContainerCallable;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\Nested\AuditedComment;
use DH\AuditorLaravel\Tests\Fixtures\IgnoreDraftBody;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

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
        $resolver = $this->providerConfiguration()->getIgnoredColumnsResolver();
        $this->assertInstanceOf(ContainerCallable::class, $resolver);
        $this->assertInstanceOf(IgnoreDraftBody::class, $resolver->resolve());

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
        $this->artisan('audit:clean')->doesntExpectOutputToContain('posts_audit')->assertExitCode(0);
        $this->artisan('audit:clean', ['--entity' => Post::class])
            ->expectsOutput(\sprintf('Entity "%s" has no audit table.', Post::class))
            ->assertExitCode(1)
        ;
        $this->get('/audit')->assertOk()->assertSee('comments_audit')->assertDontSee('posts_audit');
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
