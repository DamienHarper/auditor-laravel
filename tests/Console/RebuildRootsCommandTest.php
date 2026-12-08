<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Console;

use DH\AuditorLaravel\Console\RebuildRootsCommand;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\Roots\RootedNote;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[DefineEnvironment('auditPostsAndRootedNotes')]
#[CoversClass(RebuildRootsCommand::class)]
final class RebuildRootsCommandTest extends TestCase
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

    public function testItRebuildsTheMissingRows(): void
    {
        $this->createNotes();
        $this->index()->delete();

        $this->artisan('audit:roots:rebuild')
            ->expectsTable(['Audit table', 'Entries', 'Rows written', 'Skipped (v1 or no transaction id)', 'Unreadable diffs'], [['notes_audit', 2, 2, 0, 0]])
            ->expectsOutput('Audit root index rebuilt.')
            ->doesntExpectOutputToContain('were skipped')
            ->assertExitCode(0)
        ;

        $this->assertSame(2, $this->index()->count());
    }

    public function testADryRunWritesNothing(): void
    {
        $this->createNotes();
        $this->index()->delete();

        $this->artisan('audit:roots:rebuild', ['--entity' => [RootedNote::class], '--dry-run' => true])
            ->expectsTable(['Audit table', 'Entries', 'Missing rows', 'Skipped (v1 or no transaction id)', 'Unreadable diffs'], [['notes_audit', 2, 2, 0, 0]])
            ->expectsOutput('Dry run: nothing was written.')
            ->assertExitCode(0)
        ;

        $this->assertSame(0, $this->index()->count());
    }

    public function testItWarnsAboutTheSkippedEntriesAndFailsOnUnreadableOnes(): void
    {
        $this->createNotes();
        $entry = (array) DB::connection('testing')->table('notes_audit')->first();
        unset($entry['id']);
        DB::connection('testing')->table('notes_audit')->insert([['transaction_id' => null] + $entry, ['diffs' => '{not json'] + $entry]);

        $this->artisan('audit:roots:rebuild')
            ->expectsOutput('1 entries were skipped: they are legacy entries (schema v1), or have no transaction id. Their roots cannot be indexed.')
            ->expectsOutput('1 entries could not be read: their diffs are not valid JSON.')
            ->doesntExpectOutput('Audit root index rebuilt.')
            ->assertExitCode(1)
        ;
    }

    public function testItCanRunIsolated(): void
    {
        $this->createNotes();

        $this->artisan('audit:roots:rebuild', ['--isolated' => true])->expectsOutput('Audit root index rebuilt.')->assertExitCode(0);
    }

    public function testAnIsolatedRunFailsWhileAnotherRuns(): void
    {
        Cache::lock('framework'.\DIRECTORY_SEPARATOR.'command-audit:roots:rebuild', 60)->get();

        $this->artisan('audit:roots:rebuild', ['--isolated' => true])->doesntExpectOutput('Audit root index rebuilt.')->assertExitCode(1);
    }

    public function testAnEntityMayStartWithABackslash(): void
    {
        $this->createNotes();

        $this->artisan('audit:roots:rebuild', ['--entity' => ['\\'.RootedNote::class]])->expectsOutput('Audit root index rebuilt.')->assertExitCode(0);
    }

    public function testItRefusesAModelThatIsNotAudited(): void
    {
        $this->artisan('audit:roots:rebuild', ['--entity' => ['App\Models\Missing']])
            ->expectsOutput('Unknown audited entities: App\Models\Missing.')
            ->assertExitCode(1)
        ;
    }

    public function testItSaysWhenTheSelectedModelsHaveNoRoots(): void
    {
        $this->artisan('audit:roots:rebuild', ['--entity' => [Post::class]])
            ->expectsOutput('None of these models has audit roots declared by path (#[AuditRoot] or the "roots" option), or an audit table. Nothing to index.')
            ->assertExitCode(0)
        ;
    }

    #[DefineEnvironment('auditPostsOnly')]
    public function testItSaysWhenNoModelHasRoots(): void
    {
        $this->artisan('audit:roots:rebuild')
            ->expectsOutput('No audited model has audit roots declared by path (#[AuditRoot] or the "roots" option). Nothing to index.')
            ->assertExitCode(0)
        ;
    }

    protected function auditPostsAndRootedNotes(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => [], RootedNote::class => []]);
    }

    protected function auditPostsOnly(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => []]);
    }

    private function createNotes(): void
    {
        $post = Post::create(['title' => 'Post']);
        RootedNote::create(['body' => 'First', 'post_id' => $post->id]);
        RootedNote::create(['body' => 'Second', 'post_id' => $post->id]);
    }

    private function index(): Builder
    {
        return DB::connection('testing')->table('audit_root')->where('audit_table', 'notes_audit');
    }
}
