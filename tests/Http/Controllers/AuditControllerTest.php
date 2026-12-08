<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Http\Controllers;

use DH\AuditorLaravel\Http\Controllers\AuditController;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(AuditController::class)]
final class AuditControllerTest extends TestCase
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

    public function testIndexListsTheAuditedEntities(): void
    {
        $this->get('/audit')
            ->assertOk()
            ->assertSee('Post')
            ->assertSee('posts_audit')
        ;
    }

    public function testShowListsTheEntriesOfAnEntity(): void
    {
        $this->actingAs(new GenericUser(['id' => 42]));
        $post = Post::create(['title' => 'First']);
        $post->update(['title' => 'Second']);

        $this->get('/audit/'.str_replace('\\', '-', Post::class))
            ->assertOk()
            ->assertSee('2 entries total')
            ->assertSee('INSERT')
            ->assertSee('UPDATE')
            ->assertSee('(#42)')
        ;
    }

    public function testShowAnswersNotFoundForAnUnknownEntity(): void
    {
        $this->get('/audit/App-Models-Unknown')->assertNotFound();
    }

    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true]]);
        $app['config']->set('auditor.viewer', ['enabled' => true, 'middleware' => []]);
    }
}
