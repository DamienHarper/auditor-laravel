<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Blame;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Configuration;
use DH\Auditor\User\User;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Foundation\Application;

/**
 * Blames the changes made by an Artisan command on the command, as auditor-bundle does: while it runs, the user is the
 * command name and the audit entries get "via": {"type": "console", "label": "<command name>"}.
 *
 * A command called with Artisan::call() from another one is blamed until it ends, then the outer command again; one
 * called from an HTTP request or a queued job is not: its changes keep the user and the context of the caller.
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

    public function __construct(
        private readonly Configuration $configuration,
        private readonly QueueBlame $queueBlame,
        private readonly Application $app,
    ) {}

    public function onCommandStarting(CommandStarting $event): void
    {
        // a command called with Artisan::call() from an HTTP request or a queued job keeps the user and the context of
        // its caller
        if (!$this->app->runningInConsole() || $this->queueBlame->isProcessingJob()) {
            return;
        }

        $command = $event->command;
        $context = new BlameContext(self::CONTEXT_TYPE, $command);

        // restored when the command ends: the provider set before it, which may be a custom one
        $this->commands[] = ['command' => $command, 'previousProvider' => $this->configuration->getUserProvider(), 'context' => $context];
        $this->configuration->setUserProvider(static fn (): User => new User($command, $command));
        $this->configuration->getBlameContextStack()->push($context);
    }

    public function onCommandFinished(CommandFinished $event): void
    {
        // the innermost running command of that name: the commands started after it and not finished end with it; a
        // command this listener did not see start restores nothing
        $key = array_key_last(array_filter($this->commands, static fn (array $running): bool => $running['command'] === $event->command));
        if (null === $key) {
            return;
        }

        $ended = $this->commands[$key];
        $this->commands = \array_slice($this->commands, 0, $key);

        if (\is_callable($ended['previousProvider'])) {
            $this->configuration->setUserProvider($ended['previousProvider']);
        }

        // the contexts the command left on the stack go with its own
        ContextUnwinder::unwindTo($this->configuration->getBlameContextStack(), $ended['context']);
    }
}
