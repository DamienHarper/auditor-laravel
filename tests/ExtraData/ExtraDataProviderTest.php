<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\ExtraData;

use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\ExtraData\ExtraDataProvider;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The opt-in extra data provider records the name of the route.
 *
 * @internal
 */
#[CoversClass(ExtraDataProvider::class)]
final class ExtraDataProviderTest extends TestCase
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

    public function testTheRouteNameIsRecorded(): void
    {
        $this->post('/posts')->assertOk();

        $this->assertSame(['route' => 'posts.store'], $this->lastEntry()->extraData);
    }

    public function testNothingIsRecordedForAnUnnamedRoute(): void
    {
        $this->post('/unnamed')->assertOk();

        $this->assertNull($this->lastEntry()->extraData);
    }

    public function testNothingIsRecordedOutsideARequest(): void
    {
        Post::create(['title' => 'From a command']);

        $this->assertNull($this->lastEntry()->extraData);
    }

    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true]]);
        $app['config']->set('auditor.extra_data_provider', ExtraDataProvider::class);
    }

    #[\Override]
    protected function defineRoutes($router): void
    {
        $create = static function (): string {
            Post::create(['title' => 'From a request']);

            return 'ok';
        };
        $router->post('/posts', $create)->name('posts.store');
        $router->post('/unnamed', $create);
    }

    private function lastEntry(): Entry
    {
        $entries = $this->app->make(Reader::class)->createQuery(Post::class)->execute();
        $entry = reset($entries);
        $this->assertInstanceOf(Entry::class, $entry);

        return $entry;
    }
}
