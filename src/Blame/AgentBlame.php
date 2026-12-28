<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Blame;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\InvokingTool;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Ai\Tools\AgentTool;

/**
 * Attributes the changes made by the tools of a Laravel AI agent to it: while a tool runs, the audit entries get
 * "via": {"type": "agent", "label": "SupportAgent", "data": {"tool": "RefundOrder", "call": "…", "run": "…"}}. The user
 * the agent acts for stays the blamed one. The arguments of the tools are not written.
 *
 * The run is the invocation of the agent, the one of the first agent for the tools of a sub-agent.
 */
final class AgentBlame
{
    /**
     * The first invocation of the running sub-agents, by their own.
     *
     * @var array<string, string>
     */
    private array $runs = [];

    /**
     * The running tools, by call.
     *
     * @var array<string, array{invocation: string, context: BlameContext}>
     */
    private array $tools = [];

    public function __construct(private readonly BlameContextStack $stack) {}

    public function onAgentStarting(PromptingAgent $event): void
    {
        $parent = $event->prompt->parentInvocationId;
        if (null !== $parent) {
            $this->runs[$event->invocationId] = $this->runs[$parent] ?? $parent;
        }
    }

    public function onInvokingTool(InvokingTool $event): void
    {
        // a sub-agent has tools of its own; streamed, it gives control back to the application before it ends, whose
        // changes are not those of the agent
        if ($event->tool instanceof AgentTool) {
            return;
        }

        $context = BlameContext::agent(
            self::name($event->agent),
            self::name($event->tool),
            $event->toolInvocationId,
            $this->runs[$event->invocationId] ?? $event->invocationId,
            $this->stack->current(),
        );

        $this->tools[$event->toolInvocationId] = ['invocation' => $event->invocationId, 'context' => $context];
        $this->stack->push($context);
    }

    public function onToolEnded(ToolFailed|ToolInvoked $event): void
    {
        $this->end($event->toolInvocationId);
    }

    /**
     * The tools whose end was not told (a listener threw) end with their agent.
     */
    public function onAgentEnded(AgentFailed|AgentPrompted $event): void
    {
        unset($this->runs[$event->invocationId]);
        foreach ($this->tools as $call => $tool) {
            if ($tool['invocation'] === $event->invocationId) {
                $this->end($call);
            }
        }
    }

    /**
     * Forgets the running agents and tools: the stack is reset by the caller.
     */
    public function reset(): void
    {
        $this->runs = [];
        $this->tools = [];
    }

    private function end(string $call): void
    {
        $context = $this->tools[$call]['context'] ?? null;
        unset($this->tools[$call]);
        if ($context instanceof BlameContext) {
            $this->stack->popTo($context);
        }
    }

    /**
     * Name of an agent or of a tool, as Laravel AI tells it: its name() method, or else its short class name.
     */
    private static function name(object $subject): string
    {
        $name = \is_callable([$subject, 'name']) ? $subject->name() : null;

        return \is_string($name) && '' !== $name ? $name : class_basename(get_debug_type($subject));
    }
}
