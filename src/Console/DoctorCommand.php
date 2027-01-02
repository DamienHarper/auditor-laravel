<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\Auditor\Auditor;
use DH\Auditor\Provider\Eloquent\Auditing\NotAuditedReason;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Diagnostic\Check;
use DH\Auditor\Provider\Eloquent\Diagnostic\Doctor;
use DH\Auditor\Provider\Eloquent\Diagnostic\Finding;
use DH\Auditor\Provider\Eloquent\Diagnostic\ModelReport;
use DH\Auditor\Provider\Eloquent\Diagnostic\Severity;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Discovery\ModelDiscovery;
use DH\AuditorLaravel\Tests\Console\DoctorCommandTest;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * @see DoctorCommandTest
 */
class DoctorCommand extends Command
{
    protected $signature = 'audit:doctor
        {model? : Model to explain column by column (class name, or short name when it is unique)}';

    protected $description = 'Explain why changes are not audited.';

    protected $help = <<<'HELP'
        The <info>%command.name%</info> command looks for what prevents changes from being audited: disabled auditing,
        model events muted, models not discovered, attributes not imported, stale caches, relations without pivot
        class, audit tables missing or not up to date.

          <info>php %command.full_name%</info>
          <info>php %command.full_name% 'App\Models\Post'</info>

        With a model, it also tells whether each of its columns is audited, and why not. Run it in the environment that
        has the problem: the configuration and the caches differ from one to another. It writes nothing to the database,
        and fails when it finds an error or when the given model is not audited.
        HELP;

    public function handle(Auditor $auditor, ModelDiscovery $discovery): int
    {
        $paths = (array) config('auditor.discover', []);
        // the models marked #[Auditable] elsewhere in the application are not audited: the doctor tells it
        $doctor = new Doctor($auditor, array_values(array_unique([...$discovery->models($paths), ...$discovery->discover([app_path()])])));
        $checks = [$this->checkDiscovery($discovery, $paths), ...$doctor->examine()];

        $name = $this->argument('model');
        $model = null;
        if (\is_string($name) && $doctor->areModelsLoaded()) {
            $candidates = $doctor->resolveModel($name);
            if (1 !== \count($candidates)) {
                $this->components->error([] === $candidates
                    ? \sprintf('No model is named "%s": give its class name with its namespace.', $name)
                    : \sprintf('"%s" is ambiguous: %s.', $name, implode(', ', $candidates)));

                return self::FAILURE;
            }

            $model = $candidates[0];
        }

        $failed = false;
        foreach ($checks as $check) {
            // with a model, the findings about the other ones are left out
            $check = null === $model ? $check : new Check($check->label, array_values(array_filter($check->findings, static fn (Finding $finding): bool => $finding->concerns($model))));
            $this->renderCheck($check);
            $failed = $failed || $check->has(Severity::Error);
        }

        if (null !== $model) {
            $report = $doctor->report($model);
            $this->renderReport($report);
            $failed = $failed || $report->reason instanceof NotAuditedReason;
        }

        if ($failed) {
            $this->components->error('Changes are not audited, or cannot be written: see the errors above.');

            return self::FAILURE;
        }

        $this->components->info('No error found.');
        $this->line([
            '  An entry is still missing? The auditor never sees:',
            ...$this->directQueryLimits($auditor, $model),
            '    - what the database changes by itself (triggers, foreign key cascades), nor SQL run on the PDO connection itself,',
            '    - a change after an observer returned false from created(), updated() or deleted(),',
            '    - the changes of a transaction that is not committed,',
            '    - what a process started before the last deployment does: restart the queue workers and Octane.',
        ]);

        return self::SUCCESS;
    }

    /**
     * What is not audited of the queries that fire no model event, as the "direct_queries" options tell.
     *
     * @return list<string>
     */
    private function directQueryLimits(Auditor $auditor, ?string $model): array
    {
        /** @var EloquentProvider $provider */
        $provider = $auditor->getProvider(EloquentProvider::class);

        /** @var Configuration $configuration */
        $configuration = $provider->getConfiguration();

        $models = array_filter(array_keys($configuration->getEntities()), $provider->isAudited(...));
        // the direct queries on a pivot table are never looked at
        $audited = array_filter($models, static fn (string $name): bool => !is_subclass_of($name, Pivot::class) && Configuration::DIRECT_QUERIES_AUDIT === $configuration->getDirectQueries($name));

        $limits = [];
        if ([] !== array_diff(null === $model ? $models : [$model], $audited)) {
            $limits = [
                '    - the statements of the query builder (Post::query()->update()) nor raw SQL: only the events of the models,',
                '    - saveQuietly(), withoutEvents() and the other methods that mute these events,',
                [] === $audited
                    ? '      unless the "direct_queries" option is "audit",'
                    : '      except on the tables "direct_queries" audits,',
            ];
        }

        if ([] !== $audited) {
            $limits[] = '    - the pivot tables changed without the methods of their relation, nor bulk loads (COPY, LOAD DATA),';
        }

        if ([] !== $audited && Configuration::DIRECT_QUERIES_UNSUPPORTED_LOG === $configuration->getDirectQueriesUnsupported()) {
            $limits[] = '    - the queries "direct_queries" cannot audit: with "direct_queries_unsupported" set to "log", they run, and';
            $limits[] = '      only a warning is logged,';
        }

        return $limits;
    }

    /**
     * @param array<mixed> $paths
     */
    private function checkDiscovery(ModelDiscovery $discovery, array $paths): Check
    {
        $findings = [];
        foreach ($paths as $path) {
            if (!\is_string($path) || !is_dir($path)) {
                $findings[] = new Finding(Severity::Warning, \sprintf('The "discover" directory %s does not exist: no model is found there.', \is_string($path) ? $path : get_debug_type($path)), 'Fix "discover" in config/auditor.php, or list the models in "entities".');
            }
        }

        foreach ($discovery->failures($paths) as $class => $error) {
            $findings[] = new Finding(Severity::Error, \sprintf('"%s" is skipped, its class cannot be loaded: %s', $class, $error), null, [$class]);
        }

        $cache = AuditorServiceProvider::discoveredModelsCachePath($this->laravel);
        if (is_file($cache)) {
            $discovered = $discovery->discover($paths);
            $cached = array_filter((array) require $cache, \is_string(...));
            // a model listed in "entities" is audited whatever the cache holds
            $added = array_values(array_diff($discovered, $cached, array_keys((array) config('auditor.entities', []))));
            $removed = array_values(array_diff($cached, $discovered));
            if ([] !== $added) {
                $findings[] = new Finding(Severity::Error, \sprintf('The cached list of the discovered models is out of date, these ones are not audited: %s.', implode(', ', $added)), 'Run auditor:cache (or "optimize") at each deployment, or auditor:clear in development.', $added);
            }

            if ([] !== $removed) {
                $findings[] = new Finding(Severity::Warning, \sprintf('The cached list of the discovered models names models that have no #[Auditable] any more: %s.', implode(', ', $removed)), 'Run auditor:cache, or auditor:clear.', $removed);
            }
        }

        $config = $this->laravel->getCachedConfigPath();
        $source = config_path('auditor.php');
        if ($this->laravel->configurationIsCached() && is_file($source) && filemtime($source) > filemtime($config)) {
            $findings[] = new Finding(Severity::Warning, 'config/auditor.php changed since the configuration was cached: the former options apply.', 'Run config:cache, or config:clear in development.');
        }

        return new Check('Model discovery', $findings);
    }

    private function renderCheck(Check $check): void
    {
        $this->line(\sprintf(
            ' %s %s',
            match (true) {
                $check->has(Severity::Error) => '<fg=red>✗</>',
                $check->has(Severity::Warning) => '<fg=yellow>!</>',
                default => '<fg=green>✓</>',
            },
            OutputFormatter::escape($check->label),
        ));

        foreach ($check->findings as $finding) {
            $this->line(\sprintf(
                '     %s %s',
                match ($finding->severity) {
                    Severity::Error => '<fg=red>Error:</>',
                    Severity::Warning => '<fg=yellow>Warning:</>',
                    Severity::Info => '<fg=gray>Note:</>',
                },
                OutputFormatter::escape($finding->message),
            ));
            if (null !== $finding->advice) {
                $this->line(\sprintf('     → %s', OutputFormatter::escape($finding->advice)));
            }
        }
    }

    private function renderReport(ModelReport $report): void
    {
        $this->newLine();
        $this->line(\sprintf(' <options=bold>%s</>', OutputFormatter::escape($report->model)));
        $this->line(\sprintf('   Audited: %s', $report->reason instanceof NotAuditedReason ? 'no, '.OutputFormatter::escape($report->reason->describe()) : 'yes'));
        $this->line(\sprintf('   Audit table: %s', $report->auditTable ?? 'none'));
        $this->line(\sprintf('   Last entry: %s', $report->lastEntry ?? 'none'));

        if ($report->reason instanceof NotAuditedReason) {
            return;
        }

        $rows = [];
        foreach ($report->fields as $field => $reason) {
            $rows[] = [$field, $reason instanceof NotAuditedReason ? 'no' : 'yes', $reason instanceof NotAuditedReason ? OutputFormatter::escape($reason->describe()) : ''];
        }

        foreach ($report->relations as $relation => $isAudited) {
            $rows[] = [$relation.'()', $isAudited ? 'yes' : 'no', $isAudited ? '' : 'the relation is ignored, or has no pivot class (->using())'];
        }

        $this->table(['Column or relation', 'Audited', 'Why not'], $rows);
    }
}
