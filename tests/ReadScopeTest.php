<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests;

use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Facades\Auditor;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\ReadScope\TenantExtraData;
use DH\AuditorLaravel\Tests\Fixtures\ReadScope\TenantScope;
use DH\AuditorLaravel\Tests\Fixtures\ReadScope\VisiblePostScope;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The "read_scope" option: what the reader, the facade and the viewer can read.
 *
 * @internal
 */
#[CoversClass(AuditorServiceProvider::class)]
#[DefineEnvironment('scopeToTheFirstPost')]
final class ReadScopeTest extends TestCase
{
    private Post $first;

    private Post $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        $this->artisan('audit:schema:update')->assertExitCode(0);
        $this->first = Post::create(['title' => 'First']);
        $this->second = Post::create(['title' => 'Second']);
        $this->app->make('config')->set('audit_test.visible_post', $this->first->id);
    }

    protected function tearDown(): void
    {
        DB::connection('testing')->getSchemaBuilder()->dropIfExists('posts_audit');
        $this->dropPostTable();
        parent::tearDown();
    }

    public function testTheReaderOnlyReadsTheEntriesInTheScope(): void
    {
        $this->assertInstanceOf(VisiblePostScope::class, $this->app->make(Configuration::class)->getReadScope());
        $this->assertSame([(string) $this->first->id], $this->objectIds($this->app->make(Reader::class)->createQuery(Post::class)->execute()));
    }

    public function testTheScopeIsReadAtEachQuery(): void
    {
        $this->app->make('config')->set('audit_test.visible_post', $this->second->id);

        $this->assertSame([(string) $this->second->id], $this->objectIds($this->app->make(Reader::class)->createQuery(Post::class)->execute()));
    }

    public function testACallerCannotWidenTheScope(): void
    {
        // a filter on the same column is ANDed with the scope, not merged into one IN clause
        $query = $this->app->make(Reader::class)->createQuery(Post::class, ['object_id' => (string) $this->second->id]);

        $this->assertSame([], $query->execute());
        // removing the filters of the query keeps those of the scope
        $this->assertSame([(string) $this->first->id], $this->objectIds($query->resetQueryPart('filters')->execute()));
    }

    public function testTheFacadeReadsThroughTheScope(): void
    {
        $this->assertSame([(string) $this->first->id], $this->objectIds(Auditor::createQuery(Post::class)->execute()));
    }

    public function testTheViewerShowsTheEntriesInTheScope(): void
    {
        [$first, $second] = DB::connection('testing')->table('posts_audit')->orderBy('id')->pluck('transaction_id')->all();

        $this->get('/audit/'.str_replace('\\', '-', Post::class))
            ->assertOk()
            ->assertSee('1 action')
            ->assertSee(\sprintf('data-dh-auditor-action="%s"', $first), false)
            ->assertDontSee(\sprintf('data-dh-auditor-action="%s"', $second), false)
        ;
    }

    #[DefineEnvironment('scopeToTheCurrentTenant')]
    public function testATenantScopeReadsTheExtraData(): void
    {
        $this->app->make('config')->set('audit_test.tenant', 'acme');
        $acme = Post::create(['title' => 'Acme']);
        $this->app->make('config')->set('audit_test.tenant', 'globex');
        Post::create(['title' => 'Globex']);

        $this->app->make('config')->set('audit_test.tenant', 'acme');

        $this->assertSame([(string) $acme->id], $this->objectIds($this->app->make(Reader::class)->createQuery(Post::class)->execute()));
    }

    public function testThereIsNoScopeByDefault(): void
    {
        $defaults = require __DIR__.'/../config/auditor.php';
        $this->assertIsArray($defaults);
        $this->assertArrayHasKey('read_scope', $defaults);
        $this->assertNull($defaults['read_scope']);

        // a published config of an earlier version has no such key
        $this->app->make('config')->set('auditor', array_diff_key($this->app->make('config')->get('auditor'), ['read_scope' => true]));
        $this->app->forgetInstance(Configuration::class);

        $this->assertNull($this->app->make(Configuration::class)->getReadScope());
    }

    public function testAReadScopeMustBeCallable(): void
    {
        $this->app->make('config')->set('auditor.read_scope', 'tenant');
        $this->app->forgetInstance(Configuration::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "auditor.read_scope" option must be a callable or the name of an invokable class, string given.');

        $this->app->make(Configuration::class);
    }

    protected function scopeToTheCurrentTenant(Application $app): void
    {
        $app['config']->set('auditor.read_scope', TenantScope::class);
        $app['config']->set('auditor.extra_data_provider', TenantExtraData::class);
    }

    protected function scopeToTheFirstPost(Application $app): void
    {
        $app['config']->set('auditor.read_scope', VisiblePostScope::class);
        $app['config']->set('auditor.entities', [Post::class => []]);
        $app['config']->set('auditor.viewer', ['enabled' => true, 'middleware' => []]);
    }

    /**
     * @param array<Entry> $entries
     *
     * @return list<string>
     */
    private function objectIds(array $entries): array
    {
        return array_values(array_unique(\array_map(static fn (Entry $entry): string => $entry->objectId, $entries)));
    }
}
