<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Viewer;

use DH\AuditorLaravel\History\Part\ObjectReference;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use DH\AuditorLaravel\Viewer\ObjectExistence;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(ObjectExistence::class)]
#[DefineEnvironment('auditThePosts')]
final class ObjectExistenceTest extends TestCase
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

    public function testMarksTheObjectsThatNoLongerExist(): void
    {
        $kept = Post::create(['title' => 'Kept']);
        $existence = $this->app->make(ObjectExistence::class);
        $existing = new ObjectReference(Post::class, (string) $kept->id, 'Kept');
        $deleted = new ObjectReference(Post::class, '999', 'Deleted');
        $notPrimed = new ObjectReference(Post::class, '998', 'Not primed');

        $existence->prime([$existing, $deleted]);

        $this->assertFalse($existence->isDeleted($existing));
        $this->assertTrue($existence->isDeleted($deleted));
        $this->assertFalse($existence->isDeleted($notPrimed), 'A reference not primed is never marked.');

        $existence->reset();
        $this->assertFalse($existence->isDeleted($deleted));
    }

    public function testReadsEachObjectOnce(): void
    {
        $existence = $this->app->make(ObjectExistence::class);
        $reference = new ObjectReference(Post::class, '999', 'Deleted');
        $existence->prime([$reference]);

        DB::connection('testing')->enableQueryLog();
        $existence->prime([$reference]);

        $this->assertSame([], DB::connection('testing')->getQueryLog());
        $this->assertTrue($existence->isDeleted($reference));
    }

    public function testAnIdentifierThatCannotBeAKeyIsNotQueried(): void
    {
        $existence = $this->app->make(ObjectExistence::class);
        $reference = new ObjectReference(Post::class, 'not-a-key', 'Odd');

        DB::connection('testing')->enableQueryLog();
        $existence->prime([$reference]);

        $this->assertSame([], DB::connection('testing')->getQueryLog(), 'An integer key cannot hold it.');
        $this->assertTrue($existence->isDeleted($reference));
    }

    public function testAModelThatIsNotAuditedIsNeverMarked(): void
    {
        // no users table: a query would fail
        $existence = $this->app->make(ObjectExistence::class);
        $references = [new ObjectReference(User::class, '1', 'Jane'), new ObjectReference('App\Models\Unknown', '1', 'Unknown')];

        $existence->prime($references);

        $this->assertFalse($existence->isDeleted($references[0]));
        $this->assertFalse($existence->isDeleted($references[1]));
    }

    protected function auditThePosts(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => []]);
    }
}
