<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Blame;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Configuration;
use DH\Auditor\User\User;
use DH\Auditor\User\UserInterface;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Log\Context\Repository as Context;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;

/**
 * Blames the changes made by a queue worker on the job, and on the user who dispatched it.
 *
 * - When a job is dispatched, the current user (the one of the current blame context, or else the one returned by the
 *   user provider) is added to the hidden data of Laravel's Context, which travels with the job payload
 *   (blame_job_dispatcher option).
 * - When a worker processes the job, its changes are made in a "queue" blame context labelled with the job name: the
 *   audit entries get "via": {"type": "queue", "label": "App\\Jobs\\…", "data": {"connection": …, "queue": …}} and
 *   blame the dispatcher instead of the worker command.
 *
 * Jobs run synchronously (the "sync" connection) are not affected: they keep the context and the user of the code that
 * dispatched them, as in auditor-bundle.
 */
final class QueueBlame
{
    public const string CONTEXT_TYPE = 'queue';

    public const string CONTEXT_KEY = 'auditor_blame';

    /**
     * The jobs being processed, innermost last, with their blame context and the user provider in place before them.
     *
     * @var list<array{job: Job, context: BlameContext, previousProvider: mixed}>
     */
    private array $jobs = [];

    public function __construct(
        private readonly Configuration $configuration,
        private readonly bool $blameDispatcher,
    ) {}

    /**
     * Adds the current user to the Context that is dehydrated into the payload of a job.
     */
    public function onContextDehydrating(Context $context): void
    {
        if (!$this->blameDispatcher) {
            return;
        }

        $user = $this->configuration->getBlameContextStack()->current()?->user;

        if (!$user instanceof UserInterface) {
            $userProvider = $this->configuration->getUserProvider();
            $user = \is_callable($userProvider) ? $userProvider() : null;
        }

        if (!$user instanceof UserInterface || (null === $user->identifier && null === $user->username)) {
            return;
        }

        $context->addHidden(self::CONTEXT_KEY, [
            'id' => $user->identifier,
            'username' => $user->username,
            'fqdn' => $user->fqdn,
            'impersonator' => $user->impersonator instanceof UserInterface ? [
                'id' => $user->impersonator->identifier,
                'username' => $user->impersonator->username,
                'fqdn' => $user->impersonator->fqdn,
            ] : null,
        ]);
    }

    /**
     * Runs after Laravel has hydrated the Context of the job, for a job of a worker: a job of the "sync" connection
     * (SyncJob) is left out by the caller.
     */
    public function onJobProcessing(JobProcessing $event, Context $context): void
    {
        $job = $event->job;
        if (!$job instanceof Job) {
            return;
        }

        $blame = $context->getHidden(self::CONTEXT_KEY);
        $dispatcher = \is_array($blame) ? self::user($blame) : null;
        $blameContext = new BlameContext(
            self::CONTEXT_TYPE,
            $job->resolveName(),
            ['connection' => $event->connectionName, 'queue' => $job->getQueue()],
            $dispatcher,
        );

        $this->jobs[] = ['job' => $job, 'context' => $blameContext, 'previousProvider' => $this->configuration->getUserProvider()];
        // the dispatcher is also blamed in the contexts the job pushes, and is the dispatcher of the jobs it dispatches
        if ($dispatcher instanceof User) {
            $this->configuration->setUserProvider(static fn (): User => $dispatcher);
        }

        $this->configuration->getBlameContextStack()->push($blameContext);
    }

    public function isProcessingJob(): bool
    {
        return [] !== $this->jobs;
    }

    public function onJobEnded(JobExceptionOccurred|JobFailed|JobProcessed $event): void
    {
        // a job this listener did not see start, or already ended (a failure raises two events)
        $key = array_key_last(array_filter($this->jobs, static fn (array $processing): bool => $processing['job'] === $event->job));
        if (null === $key) {
            return;
        }

        $ended = $this->jobs[$key];
        $this->jobs = \array_slice($this->jobs, 0, $key);

        if (\is_callable($ended['previousProvider'])) {
            $this->configuration->setUserProvider($ended['previousProvider']);
        }

        // contexts pushed by the job and left on the stack go with its own, so that they do not leak into the next job
        ContextUnwinder::unwindTo($this->configuration->getBlameContextStack(), $ended['context']);
    }

    /**
     * @param array<mixed> $blame
     */
    private static function user(array $blame): User
    {
        return new User(
            self::string($blame['id'] ?? null),
            self::string($blame['username'] ?? null),
            self::string($blame['fqdn'] ?? null),
            \is_array($blame['impersonator'] ?? null) ? self::user($blame['impersonator']) : null,
        );
    }

    private static function string(mixed $value): ?string
    {
        return \is_string($value) ? $value : null;
    }
}
