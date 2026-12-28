<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Blame;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Blame\AgentBlame;
use DH\AuditorLaravel\Tests\Fixtures\Agents\EditorAgent;
use DH\AuditorLaravel\Tests\Fixtures\Agents\RenamePost;
use DH\AuditorLaravel\Tests\Fixtures\Agents\SupportAgent;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Ai;
use Laravel\Ai\AiServiceProvider;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\InvokingTool;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Ai\Promptable;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\ToolCall;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The changes made by the tools of a Laravel AI agent are attributed to it, and blamed on the user it acts for.
 *
 * @internal
 */
#[CoversClass(AgentBlame::class)]
final class AgentBlameTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        $this->artisan('audit:schema:update')->assertExitCode(0);
        $user = new User();
        $user->forceFill(['id' => 42, 'email' => 'julie@example.com']);
        $this->actingAs($user);
        Post::create(['title' => 'Draft']);
    }

    protected function tearDown(): void
    {
        DB::connection('testing')->getSchemaBuilder()->dropIfExists('posts_audit');
        $this->dropPostTable();
        parent::tearDown();
    }

    public function testTheChangeOfAToolIsAttributedToItsAgent(): void
    {
        SupportAgent::fake([$this->rename('Hello'), 'Done.']);

        $response = new SupportAgent()->prompt('Rename my post.');
        Post::query()->firstOrFail()->update(['title' => 'By hand']);

        [$byHand, $byAgent] = $this->entries();
        $this->assertNull($byHand->via, 'The context ends with the tool.');
        $this->assertSame('julie@example.com', $byAgent->username, 'The user the agent acts for stays blamed.');
        $this->assertSame(['type' => 'agent', 'label' => 'SupportAgent'], array_diff_key((array) $byAgent->via, ['data' => 0]));
        $this->assertSame(['tool', 'call', 'run'], array_keys($byAgent->via['data'] ?? []), 'The arguments of the tool are not written.');
        $this->assertSame('RenamePost', $byAgent->via['data']['tool']);
        $this->assertSame($response->invocationId, $byAgent->via['data']['run']);
    }

    public function testTheContextEndsWithAToolThatFails(): void
    {
        SupportAgent::fake([$this->rename('fail'), 'Sorry.']);

        try {
            new SupportAgent()->prompt('Rename my post.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The tool failed.', $exception->getMessage());
        }

        $this->assertSame('SupportAgent', $this->entries()[0]->via['label'] ?? null);
        $this->assertTrue($this->stack()->isEmpty());
    }

    public function testTheToolsOfASubAgentKeepTheRunOfTheFirstAgent(): void
    {
        SupportAgent::fake([new ToolCall('call_1', 'editor', ['task' => 'Rename the post.']), 'Done.']);
        EditorAgent::fake([$this->rename('Hello'), 'Renamed.']);

        $response = new SupportAgent()->prompt('Rename my post.');

        $via = $this->entries()[0]->via;
        $this->assertSame('editor', $via['label'] ?? null);
        $this->assertSame($response->invocationId, $via['data']['run'] ?? null);
        $this->assertTrue($this->stack()->isEmpty());
    }

    public function testAStreamedAgent(): void
    {
        SupportAgent::fake([$this->rename('Hello'), 'Done.']);

        foreach (new SupportAgent()->stream('Rename my post.') as $event) {
            unset($event);
        }

        $this->assertSame('SupportAgent', $this->entries()[0]->via['label'] ?? null);
        $this->assertTrue($this->stack()->isEmpty());
    }

    /**
     * The stream of a sub-agent gives control back to the application while the tool that calls it runs.
     */
    public function testTheChangesOfTheApplicationThatReadsAStreamAreItsOwn(): void
    {
        SupportAgent::fake([new ToolCall('call_1', 'editor', ['task' => 'Rename the post.']), 'Done.']);
        EditorAgent::fake([$this->rename('Hello'), 'Renamed.']);

        foreach (new SupportAgent()->stream('Rename my post.') as $event) {
            Post::query()->firstOrFail()->update(['body' => $event::class.$event->invocationId.uniqid()]);
            $this->assertTrue($this->stack()->isEmpty());
        }

        $byAgent = array_values(array_filter($this->entries(), static fn (Entry $entry): bool => null !== $entry->via));
        $this->assertCount(1, $byAgent, 'The change of the tool only.');
        $this->assertSame('editor', $byAgent[0]->via['label'] ?? null);
        $this->assertNotSame($event->invocationId ?? null, null);
        $this->assertSame($event->invocationId, $byAgent[0]->via['data']['run'] ?? null);
    }

    /**
     * Laravel AI only names the agents that can act as tools.
     */
    public function testAnotherNameMethodOfAnAgentIsNotCalled(): void
    {
        $agent = new class implements Agent {
            use Promptable;

            public function instructions(): string
            {
                return '';
            }

            public function name(string $locale): string
            {
                return $locale;
            }
        };
        $this->app->make('events')->dispatch(new InvokingTool('run_1', 'call_1', $agent, new RenamePost(), []));

        $this->assertStringStartsWith('Agent@anonymous', $this->stack()->current()->label ?? '');
    }

    public function testAJobOfAWorkerForgetsTheAgentsOfThePreviousOne(): void
    {
        $blame = $this->app->make(AgentBlame::class);
        $runs = new \ReflectionProperty(AgentBlame::class, 'runs');
        $runs->setValue($blame, ['inner' => 'outer']);
        $this->app->make('events')->dispatch(new JobProcessing('redis', $this->createStub(Job::class)));

        $this->assertSame([], $runs->getValue($blame));
    }

    public function testEachEndOfAToolEndsItsContextOnly(): void
    {
        $agent = new SupportAgent();
        $tool = new RenamePost();
        $events = $this->app->make('events');
        $events->dispatch(new InvokingTool('run_1', 'outer', $agent, $tool, []));
        $outer = $this->stack()->current();
        $events->dispatch(new InvokingTool('run_2', 'inner', $agent, $tool, []));
        $this->assertNotSame($outer, $this->stack()->current());

        $events->dispatch(new ToolFailed('run_2', 'inner', $agent, $tool, [], new \RuntimeException('Failed.'), 1.0));
        $this->assertSame($outer, $this->stack()->current());

        $events->dispatch(new ToolInvoked('run_1', 'outer', $agent, $tool, [], 'done', 1.0));
        $this->assertTrue($this->stack()->isEmpty());
    }

    /**
     * A tool whose end is not told: the context leaves the stack with the agent, not the one around the agent.
     */
    public function testAToolLeftRunningEndsWithItsAgent(): void
    {
        $around = new BlameContext('import', 'Batch #1');
        $this->stack()->push($around);
        SupportAgent::fake(function (): string {
            // the invocation of the agent is known by its first tool only: started here for another one
            $this->app['events']->dispatch(new InvokingTool('other', 'call_9', new SupportAgent(), new RenamePost(), []));

            return 'Done.';
        });
        new SupportAgent()->prompt('Hello.');
        $this->assertSame('agent', $this->stack()->current()?->type, 'The end of an agent does not end the tools of another one.');

        $this->app['events']->dispatch(new AgentFailed('other', new AgentPrompt(new SupportAgent(), '', [], Ai::textProvider('openai'), 'x'), new \RuntimeException('Stopped.')));

        $this->assertSame($around, $this->stack()->current());
    }

    protected function getPackageProviders($app): array
    {
        return [AuditorServiceProvider::class, AiServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('auditor.entities', [Post::class => []]);
    }

    private function rename(string $title): ToolCall
    {
        return new ToolCall('call_1', 'RenamePost', ['title' => $title]);
    }

    private function stack(): BlameContextStack
    {
        return $this->app->make(BlameContextStack::class);
    }

    /**
     * @return list<Entry> most recent first
     */
    private function entries(): array
    {
        return array_values($this->app->make(Reader::class)->createQuery(Post::class, ['page_size' => null])->execute());
    }
}
