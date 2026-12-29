<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Console;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\Console\RevertCommand;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * @internal
 */
#[CoversClass(RevertCommand::class)]
final class RevertCommandTest extends TestCase
{
    private string $hash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        $this->artisan('audit:schema:update')->assertExitCode(0);
        Post::create(['title' => 'First', 'body' => 'Body']);
        $this->hash = $this->editPost('Edited');
    }

    protected function tearDown(): void
    {
        $this->app->make('db')->connection('testing')->getSchemaBuilder()->dropIfExists('posts_audit');
        $this->dropPostTable();
        parent::tearDown();
    }

    public function testItRevertsAnActionOnceConfirmed(): void
    {
        $question = 'Operations to write: 1. Do you want to proceed?';
        $this->artisan('audit:revert', ['transactions' => [$this->hash]])
            ->expectsTable(['Operation', 'Object', 'Changes'], [['update', Post::class.'#1', 'title: "Edited" => "First"']])
            ->expectsConfirmation($question, 'no')
            ->expectsOutput('Cancelled.')
            ->assertExitCode(0)
        ;
        $this->assertTitle('Edited');

        $this->artisan('audit:revert', ['transactions' => [$this->hash]])
            ->expectsConfirmation($question, 'yes')
            ->expectsOutput('Reverted. Operations written: 1.')
            ->assertExitCode(0)
        ;
        $this->assertTitle('First');

        $this->artisan('audit:revert', ['transactions' => [$this->hash]])->expectsOutput('There is nothing to revert.')->assertExitCode(0);
    }

    public function testADryRunWritesNothing(): void
    {
        $this->artisan('audit:revert', ['transactions' => [$this->hash], '--dry-run' => true])->expectsOutput('Dry run: nothing was written.')->assertExitCode(0);
        $this->assertTitle('Edited');
    }

    public function testItNeedsForceWithoutInteraction(): void
    {
        $this->artisan('audit:revert', ['transactions' => [$this->hash], '--no-interaction' => true])
            ->expectsOutput('Nothing was written: add the "--force" option to revert without confirmation.')
            ->assertExitCode(2)
        ;
        $this->assertTitle('Edited');

        $this->artisan('audit:revert', ['transactions' => [$this->hash], '--no-interaction' => true, '--force' => true])->assertExitCode(0);
        $this->assertTitle('First');
    }

    public function testAConflictFailsUnlessAStrategyIsChosen(): void
    {
        $this->editPost('Edited again');

        $this->artisan('audit:revert', ['transactions' => [$this->hash], '--force' => true])
            ->expectsOutput('Obstacles:')
            ->expectsOutput('  - '.Post::class.'#1 (title): it was changed since.')
            ->expectsOutput('The action cannot be reverted: nothing was written.')
            ->assertExitCode(1)
        ;
        $this->assertTitle('Edited again');

        $this->artisan('audit:revert', ['transactions' => [$this->hash], '--conflict' => 'overwrite', '--force' => true])
            ->expectsOutput('Notices:')
            ->expectsOutput('  - '.Post::class.'#1 (title): it was changed since, and this change is lost.')
            ->assertExitCode(0)
        ;
        $this->assertTitle('First');
    }

    public function testWhatIsWrittenIsThePlanThatWasShown(): void
    {
        // another request, between the confirmation and the locks
        $isDone = false;
        Event::listen(static function (TransactionBeginning $event) use (&$isDone): void {
            if (!$isDone) {
                $isDone = true;
                DB::table('posts')->update(['title' => 'Meanwhile']);
            }
        });

        $this->artisan('audit:revert', ['transactions' => [$this->hash], '--conflict' => 'overwrite', '--force' => true])
            ->expectsOutput('What the revert would do has changed since: nothing was written. Run the command again.')
            ->assertExitCode(1)
        ;
        $this->assertNotSame('First', Post::findOrFail(1)->getAttribute('title'));
    }

    public function testItRevertsTheRunOfAnAgent(): void
    {
        $this->app->make(BlameContextStack::class)->run(BlameContext::agent('support', 'edit', null, 'run-1'), function (): void {
            $this->editPost('By the agent');
            Post::create(['title' => 'Created by the agent', 'body' => 'Body']);
        });

        $this->artisan('audit:revert', ['--agent-run' => 'run-1', '--force' => true])->expectsOutput('Reverted. Operations written: 2.')->assertExitCode(0);
        $this->assertTitle('Edited');
        $this->assertSame(1, Post::count());

        $this->artisan('audit:revert', ['--agent-run' => 'run-2'])->expectsOutput('No transaction was written by the agent run "run-2".')->assertExitCode(1);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[TestWith([[], 'Give the transactions to revert, or the "--agent-run" option.', 2])]
    #[TestWith([['transactions' => ['a'], '--agent-run' => 'b'], 'Give the transactions to revert, or the "--agent-run" option.', 2])]
    #[TestWith([['transactions' => ['a'], '--conflict' => 'force'], 'The "--conflict" option must be one of: refuse, skip, overwrite.', 2])]
    #[TestWith([['transactions' => ['unknown']], 'There is no audit entry for this transaction.', 1])]
    public function testWrongArguments(array $parameters, string $message, int $exitCode): void
    {
        $this->artisan('audit:revert', $parameters)->expectsOutput($message)->assertExitCode($exitCode);
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $this->assertInstanceOf(Application::class, $app);
        $app->make('config')->set('auditor.entities', [Post::class => []]);
    }

    private function editPost(string $title): string
    {
        Post::findOrFail(1)->update(['title' => $title]);

        return (string) $this->app->make(Reader::class)->createQuery(Post::class)->execute()[0]->transactionId;
    }

    private function assertTitle(string $title): void
    {
        $this->assertSame($title, Post::findOrFail(1)->getAttribute('title'));
    }
}
