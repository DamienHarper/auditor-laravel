<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Console;

use DH\Auditor\Auditor;
use DH\AuditorLaravel\Console\SnapshotCommand;
use DH\AuditorLaravel\Tests\Fixtures\OtherPost;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\SharedPost;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * @internal
 */
#[CoversClass(SnapshotCommand::class)]
#[DefineEnvironment('auditPostsAndUsers')]
final class SnapshotCommandTest extends TestCase
{
    use WithConsoleEvents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        DB::connection('testing')->getSchemaBuilder()->create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password')->nullable();
            $table->timestamps();
        });
        $this->artisan('audit:schema:update')->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        $schema = DB::connection('testing')->getSchemaBuilder();
        $schema->dropIfExists('posts_audit');
        $schema->dropIfExists('users_audit');
        $schema->dropIfExists('users');
        $this->dropPostTable();
        parent::tearDown();
    }

    public function testItSnapshotsTheModelsWithoutHistory(): void
    {
        $this->existingPosts(3);
        $audited = Post::create(['title' => 'Audited']);

        $this->artisan('audit:snapshot', ['models' => ['\\'.Post::class, Post::class], '--batch-size' => 2])
            ->expectsTable(['Model', 'Read', 'Snapshotted', 'Skipped (with a history)'], [[Post::class, 4, 3, 1]])
            ->expectsOutput('Snapshot done.')
            ->doesntExpectOutputToContain('snapshotted once')
            ->assertExitCode(0)
        ;

        $entries = DB::connection('testing')->table('posts_audit')->orderBy('id')->get();
        $this->assertCount(4, $entries);
        $snapshots = $entries->filter(static fn (object $entry): bool => str_contains((string) $entry->diffs, '"snapshot":true'));
        $this->assertCount(3, $snapshots);
        $this->assertNotContains((string) $audited->id, $snapshots->pluck('object_id')->map(\strval(...))->all());
        // two batches, a transaction id each
        $this->assertCount(2, $snapshots->pluck('transaction_id')->unique());
        // blamed on the command
        $this->assertStringContainsString('"username":"audit:snapshot"', (string) $snapshots->first()?->blame);

        // run again: nothing left to snapshot
        $this->artisan('audit:snapshot', ['models' => [Post::class]])
            ->expectsTable(['Model', 'Read', 'Snapshotted', 'Skipped (with a history)'], [[Post::class, 4, 0, 4]])
            ->assertExitCode(0)
        ;
        $this->assertSame(4, DB::connection('testing')->table('posts_audit')->count());
    }

    public function testForceSnapshotsTheModelsWithHistoryToo(): void
    {
        Post::create(['title' => 'Audited']);

        $this->artisan('audit:snapshot', ['models' => [Post::class], '--force' => true])
            ->expectsTable(['Model', 'Read', 'Snapshotted', 'Skipped (with a history)'], [[Post::class, 1, 1, 0]])
            ->assertExitCode(0)
        ;

        $this->assertSame(2, DB::connection('testing')->table('posts_audit')->count());
    }

    public function testADryRunWritesNothing(): void
    {
        $this->existingPosts(2);

        $this->artisan('audit:snapshot', ['--all' => true, '--dry-run' => true])
            ->expectsTable(['Model', 'Read', 'To snapshot', 'Skipped (with a history)'], [[Post::class, 2, 2, 0], [User::class, 0, 0, 0]])
            ->expectsOutput('Dry run: nothing was written.')
            ->assertExitCode(0)
        ;

        $this->assertSame(0, DB::connection('testing')->table('posts_audit')->count());
    }

    #[DefineEnvironment('auditPostsAndSharedPosts')]
    public function testModelsThatShareAnAuditTableAreSnapshottedOnce(): void
    {
        $this->existingPosts(2);

        $this->artisan('audit:snapshot', ['--all' => true, '--force' => true])
            ->expectsOutput(\sprintf('Models %s, %s share a table and its audit table: their rows are snapshotted once, as %s.', Post::class, SharedPost::class, Post::class))
            ->expectsTable(['Model', 'Read', 'Snapshotted', 'Skipped (with a history)'], [[Post::class, 2, 2, 0]])
            ->assertExitCode(0)
        ;

        $this->assertSame(2, DB::connection('testing')->table('posts_audit')->count());
    }

    #[DefineEnvironment('auditPostsOfTwoConnections')]
    public function testModelsOfOtherTablesThatShareAnAuditTableNeedForce(): void
    {
        $schema = DB::connection('other')->getSchemaBuilder();
        $schema->create('posts', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->text('body')->nullable();
            $table->timestamps();
        });
        $this->existingPosts(1);
        DB::connection('other')->table('posts')->insert([['title' => 'Other 1'], ['title' => 'Other 2']]);

        $this->artisan('audit:snapshot', ['--all' => true])
            ->expectsOutput(\sprintf('Models %s, %s write the rows of different tables to the same audit table: a row would be taken for one with a history when another table has a row with the same key. Use --force to snapshot all their rows.', Post::class, OtherPost::class))
            ->assertExitCode(1)
        ;
        $this->assertSame(0, DB::connection('testing')->table('posts_audit')->count());

        $this->artisan('audit:snapshot', ['--all' => true, '--force' => true])
            ->doesntExpectOutputToContain('snapshotted once')
            ->expectsTable(['Model', 'Read', 'Snapshotted', 'Skipped (with a history)'], [[Post::class, 1, 1, 0], [OtherPost::class, 2, 2, 0]])
            ->assertExitCode(0)
        ;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[TestWith([[]])]
    #[TestWith([['models' => [Post::class], '--all' => true]])]
    public function testTheModelsOrAllMustBeGiven(array $arguments): void
    {
        $this->artisan('audit:snapshot', $arguments)
            ->expectsOutput('Give the models to snapshot, or the --all option.')
            ->assertExitCode(1)
        ;
    }

    #[TestWith(['0'])]
    #[TestWith(['many'])]
    public function testAnInvalidBatchSizeIsRefused(string $batchSize): void
    {
        $this->artisan('audit:snapshot', ['--all' => true, '--batch-size' => $batchSize])
            ->expectsOutput('The "--batch-size" option must be a positive integer.')
            ->assertExitCode(1)
        ;
    }

    public function testAModelThatIsNotAuditedIsRefused(): void
    {
        $this->existingPosts(1);

        $this->artisan('audit:snapshot', ['models' => [Post::class, SharedPost::class]])
            ->expectsOutput(\sprintf('Model "%s" is not audited (unknown model or auditing disabled).', SharedPost::class))
            ->assertExitCode(1)
        ;

        $this->assertSame(0, DB::connection('testing')->table('posts_audit')->count());
    }

    public function testNothingIsSnapshottedWhenAuditingIsDisabled(): void
    {
        $this->app->make(Auditor::class)->getConfiguration()->disable();

        $this->artisan('audit:snapshot', ['--all' => true])
            ->expectsOutput('No model is audited. Nothing to snapshot.')
            ->assertExitCode(0)
        ;
    }

    public function testAnIsolatedRunDoesNothingWhileAnotherRuns(): void
    {
        $this->existingPosts(1);
        $lock = Cache::lock('framework'.\DIRECTORY_SEPARATOR.'command-audit:snapshot', 60);
        $this->assertTrue($lock->get());

        try {
            $this->artisan('audit:snapshot', ['--all' => true, '--isolated' => true])
                ->expectsOutputToContain('already running')
                ->assertExitCode(0)
            ;
        } finally {
            $lock->release();
        }

        $this->assertSame(0, DB::connection('testing')->table('posts_audit')->count());
    }

    protected function auditPostsAndUsers(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => [], User::class => []]);
    }

    protected function auditPostsOfTwoConnections(Application $app): void
    {
        $app['config']->set('database.connections.other', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('auditor.entities', [Post::class => [], OtherPost::class => []]);
    }

    protected function auditPostsAndSharedPosts(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => [], SharedPost::class => []]);
    }

    /**
     * Inserts posts that existed before auditing: no model event, no audit entry.
     */
    private function existingPosts(int $count): void
    {
        for ($i = 1; $i <= $count; ++$i) {
            DB::connection('testing')->table('posts')->insert(['title' => 'Existing '.$i]);
        }
    }
}
