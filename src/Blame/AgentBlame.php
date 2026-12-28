<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Blame;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\InvokingTool;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Events\ToolInvoked;

/**
 * Attributes the changes made by the tools of a Laravel AI agent to it: while a tool runs, the audit entries get
 * "via": {"type": "agent", "label": "SupportAgent", "data": {"tool": "RefundOrder", "call": "…", "run": "…"}}. The user
 * the agent acts for stays the blamed one. The arguments of the tools are not written.
 *
 * The run is the invocation of the agent (the one of the first agent for the tools of a sub-agent).
 */
final class AgentBlame
{
    /**
     * The running tools, innermost last.
     *
     * @var list<array{run: string, call: string, context: BlameContext}>
     */
    private array $tools = [];

    public function __construct(private readonly BlameContextStack $stack) {}

    public function onInvokingTool(InvokingTool $event): void
    {
        $context = BlameContext::agent(
            self::name($event->agent),
            self::name($event->tool),
            $event->toolInvocationId,
            $event->invocationId,
            $this->stack->current(),
        );

        $this->tools[] = ['run' => $event->invocationId, 'call' => $event->toolInvocationId, 'context' => $context];
        $this->stack->push($context);
    }

    public function onToolEnded(ToolFailed|ToolInvoked $event): void
    {
        $this->end(static fn (array $tool): bool => $tool['call'] === $event->toolInvocationId && $tool['run'] === $event->invocationId);
    }

    /**
     * The tools whose end was not told (a listener threw, a stream was left) end with their agent.
     */
    public function onAgentEnded(AgentFailed|AgentPrompted $event): void
    {
        $this->end(static fn (array $tool): bool => $tool['run'] === $event->invocationId);
    }

    /**
     * Forgets the running tools: the stack is reset by the caller.
     */
    public function reset(): void
    {
        $this->tools = [];
    }

    /**
     * Ends the first tool that matches, and the ones started after it.
     *
     * @param \Closure(array{run: string, call: string, context: BlameContext}): bool $matches
     */
    private function end(\Closure $matches): void
    {
        $key = array_find_key($this->tools, $matches);
        if (null === $key) {
            return;
        }

        $context = $this->tools[$key]['context'];
        $this->tools = \array_slice($this->tools, 0, $key);
        ContextUnwinder::unwindTo($this->stack, $context);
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
