<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Testing;

use DH\AuditorLaravel\Testing\InteractsWithAudits;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The entries of a test that runs in the transaction of DatabaseTransactions are written, and rolled back with it.
 *
 * @internal
 */
#[CoversNothing]
#[DefineEnvironment('auditPosts')]
final class DatabaseTransactionsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAudits;

    protected function setUp(): void
    {
        parent::setUp();
        // in the transaction of the test: rolled back with it
        $this->createPostTable();
        $this->artisan('audit:schema:update')->assertExitCode(0);
    }

    public function testTheEntriesOfTheTestAreWritten(): void
    {
        $post = Post::create(['title' => 'First']);
        $post->update(['title' => 'Second']);

        $this->assertAuditCount(2, $post);
        $this->assertAuditFieldChanged($post, 'title', 'First', 'Second');
    }

    public function testTheEntriesOfTheTestAreWrittenInsideATransactionOfTheTest(): void
    {
        DB::transaction(static function (): void {
            Post::create(['title' => 'First']);
        });

        $this->assertAuditCount(1, Post::class);
    }

    public function testTheEntriesOfARolledBackTransactionAreNotWritten(): void
    {
        Post::create(['title' => 'Kept']);

        try {
            DB::transaction(static function (): never {
                Post::create(['title' => 'Rolled back']);

                throw new \RuntimeException('Rolled back');
            });
        } catch (\RuntimeException) {
        }

        $this->assertAuditCount(1, Post::class);
    }

    protected function auditPosts(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => []]);
    }
}
