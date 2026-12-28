<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Blame;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use Laravel\Ai\Contracts\CanActAsTool;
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
        // no such property before Laravel AI 1.0
        $parent = $event->prompt->parentInvocationId ?? null;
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
            self::agentName($event->agent),
            self::toolName($event->tool),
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
     * Its name as a tool, or else its short class name: another name() method of the agent is not known to Laravel AI.
     */
    private static function agentName(object $agent): string
    {
        $name = $agent instanceof CanActAsTool ? $agent->name() : '';

        return '' !== $name ? $name : class_basename(get_debug_type($agent));
    }

    /**
     * The name Laravel AI gives to the model: the name() method of the tool, or else its short class name.
     */
    private static function toolName(object $tool): string
    {
        $name = \is_callable([$tool, 'name']) ? $tool->name() : null;

        return \is_string($name) && '' !== $name ? $name : class_basename(get_debug_type($tool));
    }
}
