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
#[DefineEnvironment('auditPostsAndRootedNotes')]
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

    public function testAuditCleanDeletesTheIndexRowsOfTheDeletedEntries(): void
    {
        $post = Post::create(['title' => 'Post']);
        [$first, $second] = DB::connection('testing')->transaction(static fn (): array => [
            RootedNote::create(['body' => 'First', 'post_id' => $post->id]),
            RootedNote::create(['body' => 'Second', 'post_id' => $post->id]),
        ]);
        $first->update(['body' => 'First, edited']);
        // only the insert of the first note is old: the second note shares its transaction, the update its object
        DB::connection('testing')->table('notes_audit')->where('object_id', (string) $first->id)->where('type', 'insert')->update(['created_at' => '2000-01-01 00:00:00']);

        $this->artisan('audit:clean', ['--keep-days' => 1])->expectsOutputToContain('1 audit root index row deleted')->assertExitCode(0);
        $this->artisan('audit:clean', ['--keep-days' => 1])->doesntExpectOutputToContain('audit root index')->assertExitCode(0);

        $pairs = static fn (string $table): array => DB::connection('testing')->table($table)->orderBy('id')->get()
            ->map(static fn (object $row): array => [(string) $row->object_id, (string) $row->transaction_id])->all()
        ;
        $rows = $pairs('audit_root');
        $this->assertSame($pairs('notes_audit'), $rows);
        $this->assertSame([(string) $second->id, (string) $first->id], array_column($rows, 0));
    }

    public function testAuditCleanLeavesTheIndexAloneWhenItDeletesNoEntry(): void
    {
        $post = Post::create(['title' => 'Post']);
        RootedNote::create(['body' => 'Note', 'post_id' => $post->id]);
        $row = (array) DB::connection('testing')->table('audit_root')->first();
        unset($row['id']);
        DB::connection('testing')->table('audit_root')->insert(['transaction_id' => 'written by hand'] + $row);

        $this->artisan('audit:clean', ['--keep-days' => 1])->doesntExpectOutputToContain('audit root index')->assertExitCode(0);

        $this->assertSame(2, DB::connection('testing')->table('audit_root')->count());
    }

    public function testAuditCleanAcceptsAnEntityWithALeadingBackslash(): void
    {
        $this->artisan('audit:clean', ['--entity' => '\\'.RootedNote::class])->expectsOutputToContain('notes_audit: 0 entries deleted')->assertExitCode(0);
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
    #[TestWith([['']])]
    #[TestWith([['post.']])]
    #[TestWith([['post. .author']])]
    #[TestWith([[' post']])]
    #[TestWith([['post-author']])]
    #[TestWith([['1post']])]
    public function testTheModelOptionIsChecked(mixed $value): void
    {
        $this->app->make('config')->set('auditor.entities', [PlainNote::class => ['roots' => $value]]);
        $this->app->forgetInstance(Configuration::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The "roots" option of model "%s" must be an array of relation paths, such as "post" or "post.author".', PlainNote::class));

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

    protected function auditPostsAndRootedNotes(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => [], RootedNote::class => []]);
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
