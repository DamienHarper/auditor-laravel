<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Exception\RevertException;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Revert\Reverter;
use DH\Auditor\Revert\ConflictStrategy;
use DH\Auditor\Revert\PlanDescriber;
use DH\Auditor\Revert\RevertPlan;
use DH\AuditorLaravel\Tests\Console\RevertCommandTest;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * audit:revert, the Artisan command of the Reverter of the Eloquent provider, as the Doctrine provider's RevertCommand.
 *
 * @see RevertCommandTest
 */
final class RevertCommand extends Command
{
    protected $signature = 'audit:revert
                            {transactions?* : Ids of the transactions to revert, together}
                            {--agent-run= : Revert everything that a run of an AI agent changed (the "run" of its blame context)}
                            {--conflict=refuse : What to do with a value changed since: "refuse" the revert, "skip" the value, or "overwrite" it}
                            {--dry-run : Show what the revert would do without writing anything}
                            {--force : Do not ask for confirmation}';

    protected $description = 'Revert whole actions: everything that one or several transactions changed.';

    protected $help = <<<'HELP'
        The <info>%command.name%</info> command puts back what an action changed, all of it or nothing, in one database
        transaction: the models it created are deleted, the ones it deleted are created again with their key, the
        attributes and the links it changed get their former value.

          <info>php artisan %command.name% 01JGMEXAMPLE0000000000000A --dry-run</info>
          <info>php artisan %command.name% 01JGMEXAMPLE0000000000000A</info>
          <info>php artisan %command.name% --agent-run=conversation-42 --conflict=skip</info>

        The revert is audited as any other change, and can be reverted as well.
        HELP;

    public function handle(EloquentProvider $provider): int
    {
        /** @var list<string> $transactionIds */
        $transactionIds = array_values(array_filter((array) $this->argument('transactions'), \is_string(...)));
        $run = $this->option('agent-run');
        $conflict = $this->option('conflict');
        $strategy = \is_string($conflict) ? ConflictStrategy::tryFrom($conflict) : null;
        if (null === $strategy) {
            $this->error(\sprintf('The "--conflict" option must be one of: %s.', implode(', ', array_column(ConflictStrategy::cases(), 'value'))));

            return self::INVALID;
        }

        if (\is_string($run) !== ([] === $transactionIds)) {
            $this->error('Give the transactions to revert, or the "--agent-run" option.');

            return self::INVALID;
        }

        $reverter = new Reverter($provider);

        try {
            if (\is_string($run)) {
                $transactionIds = $reverter->findAgentRun($run);
                if ([] === $transactionIds) {
                    $this->error(\sprintf('No transaction was written by the agent run "%s".', $run));

                    return self::FAILURE;
                }
            }

            $plan = $reverter->plan($transactionIds, $strategy);
            $this->show($plan);

            if ([] !== $plan->obstacles) {
                $this->error('The action cannot be reverted: nothing was written.');

                return self::FAILURE;
            }

            if ($plan->isEmpty()) {
                $this->info('There is nothing to revert.');

                return self::SUCCESS;
            }

            if (true === $this->option('dry-run')) {
                $this->info('Dry run: nothing was written.');

                return self::SUCCESS;
            }

            if (true !== $this->option('force')) {
                if (!$this->input->isInteractive()) {
                    $this->error('Nothing was written: add the "--force" option to revert without confirmation.');

                    return self::INVALID;
                }

                if (!$this->confirm(\sprintf('Operations to write: %d. Do you want to proceed?', \count($plan->operations)))) {
                    $this->info('Cancelled.');

                    return self::SUCCESS;
                }
            }

            $plan = $reverter->revert($transactionIds, $strategy, $plan->fingerprint());
        } catch (RevertException $revertException) {
            // changed between the plan and the revert, or refused by the database
            $this->show($revertException->plan);
            $this->error([] === $revertException->plan->obstacles
                ? 'What the revert would do has changed since: nothing was written. Run the command again.'
                : 'The action cannot be reverted any more: nothing was written.');

            return self::FAILURE;
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->error(OutputFormatter::escape($invalidArgumentException->getMessage()));

            return self::FAILURE;
        }

        $this->info(\sprintf('Reverted. Operations written: %d.', \count($plan->operations)));

        return self::SUCCESS;
    }

    private function show(RevertPlan $plan): void
    {
        if (!$plan->isEmpty()) {
            $this->table(['Operation', 'Object', 'Changes'], \array_map(
                static fn (array $row): array => \array_map(OutputFormatter::escape(...), $row),
                new PlanDescriber()->rows($plan),
            ));
        }

        foreach (['Obstacles' => $plan->obstacles, 'Notices' => $plan->notices] as $title => $messages) {
            if ([] === $messages) {
                continue;
            }

            $this->warn($title.':');
            foreach ($messages as $message) {
                $this->line('  - '.OutputFormatter::escape($message->message));
            }
        }
    }
}
