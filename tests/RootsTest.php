<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests;

use DH\Auditor\Provider\Eloquent\Configuration;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\Roots\NoteRoots;
use DH\AuditorLaravel\Tests\Fixtures\Roots\PlainNote;
use DH\AuditorLaravel\Tests\Fixtures\Roots\RootedNote;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Audit roots: #[AuditRoot], the "roots" model option and the "root_resolver" option.
 *
 * @internal
 */
#[CoversClass(AuditorServiceProvider::class)]
final class RootsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        DB::connection('testing')->getSchemaBuilder()->create('notes', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('post_id')->nullable();
            $table->string('body');
            $table->timestamps();
        });
        $this->artisan('audit:schema:update')->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        $schema = DB::connection('testing')->getSchemaBuilder();
        foreach (['audit_root', 'notes_audit', 'posts_audit', 'notes'] as $table) {
            $schema->dropIfExists($table);
        }
        $this->dropPostTable();
        parent::tearDown();
    }

    public function testAnEntryIsIndexedUnderTheRootOfItsAttribute(): void
    {
        $post = Post::create(['title' => 'Post']);
        RootedNote::create(['body' => 'Note', 'post_id' => $post->id]);

        $this->assertSame([[Post::class, (string) $post->id, 'post', 'notes_audit']], $this->index('notes_audit'));
    }

    #[DefineEnvironment('rootNotesInTheConfiguration')]
    public function testTheModelOptionSetsRoots(): void
    {
        $post = Post::create(['title' => 'Post']);
        PlainNote::create(['body' => 'Note', 'post_id' => $post->id]);

        $this->assertSame([[Post::class, (string) $post->id, 'post', 'notes_audit']], $this->index('notes_audit'));
    }

    #[DefineEnvironment('resolveTheRootsOfNotes')]
    public function testTheRootResolverAddsRoots(): void
    {
        $this->assertInstanceOf(NoteRoots::class, $this->app->make(Configuration::class)->getRootResolver());

        $topic = Post::create(['title' => 'Topic']);
        PlainNote::create(['body' => 'Topic']);

        $this->assertSame([[Post::class, (string) $topic->id, 'topic', 'notes_audit']], $this->index('notes_audit'));
    }

    #[TestWith(['post'])]
    #[TestWith([['post', 42]])]
    public function testTheModelOptionIsChecked(mixed $value): void
    {
        $this->app->make('config')->set('auditor.entities', [PlainNote::class => ['roots' => $value]]);
        $this->app->forgetInstance(Configuration::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The "roots" option of model "%s" must be an array of relation paths.', PlainNote::class));

        $this->app->make(Configuration::class);
    }

    public function testTheRootResolverRefusesAnythingElse(): void
    {
        $this->app->make('config')->set('auditor.root_resolver', 42);
        $this->app->forgetInstance(Configuration::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "auditor.root_resolver" option must be a callable or the name of an invokable class, int given.');

        $this->app->make(Configuration::class);
    }

    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        // #[DefineEnvironment] runs first: keep the models it sets
        if ([] === $app['config']->get('auditor.entities', [])) {
            $app['config']->set('auditor.entities', [Post::class => [], RootedNote::class => []]);
        }
    }

    protected function rootNotesInTheConfiguration(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => [], PlainNote::class => ['roots' => ['post']]]);
    }

    protected function resolveTheRootsOfNotes(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => [], PlainNote::class => []]);
        $app['config']->set('auditor.root_resolver', NoteRoots::class);
    }

    /**
     * @return list<array{string, string, string, string}> root class, root id, root path and audit table of the index rows
     */
    private function index(string $auditTable): array
    {
        return DB::connection('testing')->table('audit_root')->where('audit_table', $auditTable)->orderBy('id')->get()
            ->map(static fn (object $row): array => [(string) $row->root_class, (string) $row->root_id, (string) $row->root_path, (string) $row->audit_table])
            ->values()->all()
        ;
    }
}
