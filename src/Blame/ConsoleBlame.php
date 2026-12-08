<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Blame;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Configuration;
use DH\Auditor\User\User;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;

/**
 * Blames the changes made by an Artisan command on the command, as auditor-bundle does: while it runs, the user is the
 * command name and the audit entries get "via": {"type": "console", "label": "<command name>"}.
 *
 * A command called with Artisan::call() from another one is blamed until it ends, then the outer command again.
 */
final class ConsoleBlame
{
    public const string CONTEXT_TYPE = 'console';

    /**
     * The running commands, innermost last: the user provider in place before each of them and its blame context.
     *
     * @var list<array{command: string, previousProvider: mixed, context: BlameContext}>
     */
    private array $commands = [];

    public function __construct(private readonly Configuration $configuration) {}

    public function onCommandStarting(CommandStarting $event): void
    {
        $command = $event->command;
        $context = new BlameContext(self::CONTEXT_TYPE, $command);

        // restored when the command ends: the provider set before it, which may be a custom one
        $this->commands[] = ['command' => $command, 'previousProvider' => $this->configuration->getUserProvider(), 'context' => $context];
        $this->configuration->setUserProvider(static fn (): User => new User($command, $command));
        $this->configuration->getBlameContextStack()->push($context);
    }

    public function onCommandFinished(CommandFinished $event): void
    {
        $key = array_key_last($this->commands);
        // a command this listener did not see start: nothing to restore
        if (null === $key || $this->commands[$key]['command'] !== $event->command) {
            return;
        }

        $ended = array_pop($this->commands);
        if (\is_callable($ended['previousProvider'])) {
            $this->configuration->setUserProvider($ended['previousProvider']);
        }

        // the stack may have been reset meanwhile: only pop the context of this command
        $stack = $this->configuration->getBlameContextStack();
        if ($stack->current() === $ended['context']) {
            $stack->pop();
        }
    }
}
