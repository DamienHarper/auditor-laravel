<?php

declare(strict_types=1);

namespace DH\AuditorLaravel;

use Cron\CronExpression;
use DH\Auditor\Attribute\AuditRoot;
use DH\Auditor\Auditor;
use DH\Auditor\Blame\BlameContextStack;
use DH\Auditor\Configuration as AuditorConfiguration;
use DH\Auditor\Contract\DiffLabelResolverInterface;
use DH\Auditor\Contract\FieldLabelResolverInterface;
use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Exception\InvalidArgumentException as AuditorInvalidArgumentException;
use DH\Auditor\Integrity\Anchor\CheckpointPublisherInterface;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Integrity\Timestamp\Rfc3161TimestampAuthority;
use DH\Auditor\Integrity\Timestamp\TimestampAuthorityInterface;
use DH\Auditor\Mcp\Options as McpOptions;
use DH\Auditor\Mcp\Tool\AuditTools;
use DH\Auditor\Model\RetentionPolicy;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Eloquent\Configuration as EloquentProviderConfiguration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Service\AuditingService;
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use DH\AuditorLaravel\Blame\AgentBlame;
use DH\AuditorLaravel\Blame\ConsoleBlame;
use DH\AuditorLaravel\Blame\QueueBlame;
use DH\AuditorLaravel\Console\AdoptAuditLogsCommand;
use DH\AuditorLaravel\Console\CacheModelsCommand;
use DH\AuditorLaravel\Console\CleanAuditLogsCommand;
use DH\AuditorLaravel\Console\ClearActivityCacheCommand;
use DH\AuditorLaravel\Console\ClearModelsCommand;
use DH\AuditorLaravel\Console\CreateCheckpointCommand;
use DH\AuditorLaravel\Console\DoctorCommand;
use DH\AuditorLaravel\Console\ExportAuditLogsCommand;
use DH\AuditorLaravel\Console\GenerateIntegrityKeyCommand;
use DH\AuditorLaravel\Console\InstallCommand;
use DH\AuditorLaravel\Console\McpServerCommand;
use DH\AuditorLaravel\Console\RebuildRootsCommand;
use DH\AuditorLaravel\Console\RevertCommand;
use DH\AuditorLaravel\Console\SnapshotCommand;
use DH\AuditorLaravel\Console\UpdateSchemaCommand;
use DH\AuditorLaravel\Console\VerifyAuditLogsCommand;
use DH\AuditorLaravel\Debugbar\AuditorCollectorProvider;
use DH\AuditorLaravel\Discovery\ModelDiscovery;
use DH\AuditorLaravel\History\AuthorNameResolverInterface;
use DH\AuditorLaravel\History\ChangeDescriberLocator;
use DH\AuditorLaravel\History\HistoryPhraser;
use DH\AuditorLaravel\History\ObjectUrlResolverInterface;
use DH\AuditorLaravel\History\TranslatedFieldLabelResolver;
use DH\AuditorLaravel\History\ValueFormatter;
use DH\AuditorLaravel\History\ViewerObjectUrlResolver;
use DH\AuditorLaravel\Http\Controllers\McpController;
use DH\AuditorLaravel\Http\Controllers\ViewerController;
use DH\AuditorLaravel\Integrity\CheckpointPublishers;
use DH\AuditorLaravel\Integrity\LazyTimestampAuthority;
use DH\AuditorLaravel\Label\DiffLabelResolverLocator;
use DH\AuditorLaravel\Logging\ChannelLogger;
use DH\AuditorLaravel\Mcp\PhraserHistoryDescriber;
use DH\AuditorLaravel\Schema\UpdateSchemaAfterMigrations;
use DH\AuditorLaravel\Security\IpAnonymizingSecurityProvider;
use DH\AuditorLaravel\Security\RoleChecker;
use DH\AuditorLaravel\Security\SecurityProvider;
use DH\AuditorLaravel\Tests\AuditorServiceProviderTest;
use DH\AuditorLaravel\Translation\HistoryTranslator;
use DH\AuditorLaravel\User\UserProvider;
use DH\AuditorLaravel\View\ViewerHelpers;
use DH\AuditorLaravel\Viewer\ActionReverts;
use DH\AuditorLaravel\Viewer\ActivityGraphProvider;
use DH\AuditorLaravel\Viewer\AuditViewerUrlGenerator;
use DH\AuditorLaravel\Viewer\DatabaseIdentifier;
use DH\AuditorLaravel\Viewer\IntegrityStatuses;
use DH\AuditorLaravel\Viewer\ObjectExistence;
use DH\AuditorLaravel\Viewer\ObjectHistory;
use DH\AuditorLaravel\Viewer\Overview;
use DH\AuditorLaravel\Viewer\ViewableEntity;
use Fruitcake\LaravelDebugbar\LaravelDebugbar;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory as GuzzleHttpFactory;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Log\Context\Events\ContextDehydrating;
use Illuminate\Log\Context\Repository as ContextRepository;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\AgentStreamed;
use Laravel\Ai\Events\InvokingTool;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StreamingAgent;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Events\ToolInvoked;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @phpstan-type IntegrityOptions array{
 *     enabled: bool,
 *     signing_key: null|string,
 *     verify_keys: list<string>,
 *     schedule: null|string,
 *     timestamp: array{authorities: list<array{url: null|string, policy: null|string, name: null|string, class: null|string}>, trusted_certificates: list<string>, untrusted_certificates: list<string>},
 *     anchor: array{path: null|string, publishers: list<string>},
 *     verify: array{schedule: null|string, from_last_seal: bool, record: bool},
 * }
 *
 * @see AuditorServiceProviderTest
 */
class AuditorServiceProvider extends ServiceProvider
{
    /**
     * Seconds the Guzzle client of the timestamp authorities given by URL (when no PSR-18 client is bound) waits for a
     * connection, then for the whole request.
     */
    public const int TIMESTAMP_CONNECT_TIMEOUT = 10;

    public const int TIMESTAMP_TIMEOUT = 30;

    /**
     * The Octane events that start an operation (a request, a task or a tick) in a worker.
     */
    private const array OCTANE_OPERATIONS = [
        'Laravel\Octane\Events\RequestReceived',
        'Laravel\Octane\Events\TaskReceived',
        'Laravel\Octane\Events\TickReceived',
    ];

    private bool $hasDeferredRoutes = false;

    #[\Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/auditor.php', 'auditor');

        // 1. Symfony EventDispatcher (distinct from Laravel's illuminate/events)
        $this->app->singleton(EventDispatcher::class, static function (): EventDispatcher {
            $dispatcher = new EventDispatcher();

            // Laravel listeners of LifecycleEvent (Event::listen()) run before the entry is persisted, which happens
            // at priority -1,000,000; the dispatcher is read at each entry, so that Event::fake() applies. They get a
            // copy, whose payload is kept: stopping its propagation cannot prevent the entry from being written
            $dispatcher->addListener(LifecycleEvent::class, static function (LifecycleEvent $event): void {
                $copy = clone $event;
                Container::getInstance()->make('events')->dispatch($copy);
                $event->setPayload($copy->getPayload());
            });

            // what became of a direct query (auditor.direct_queries), for Event::listen(DirectQueryEvent::class, …)
            $dispatcher->addListener(DirectQueryEvent::class, static function (DirectQueryEvent $event): void {
                Container::getInstance()->make('events')->dispatch($event);
            });

            // A checkpoint is committed when it is dispatched: "auditor.integrity.anchor" copies it outside of the
            // database, then Event::listen(CheckpointCreatedEvent::class, …) publishes it. The copy is made first, so
            // that a listener of the application that fails does not skip it, and its failure is thrown after them, so
            // that it does not skip them either (reported as a CheckpointDispatchException, the checkpoint stays)
            $dispatcher->addListener(CheckpointCreatedEvent::class, static function (CheckpointCreatedEvent $event): void {
                $container = Container::getInstance();
                $failure = null;

                try {
                    $anchor = self::integrityOptions($container->make('config')->get('auditor.integrity'))['anchor'];
                    new CheckpointPublishers(self::checkpointPublishers($anchor, $container))($event->checkpoint);
                } catch (\Throwable $throwable) {
                    $failure = $throwable;
                }

                try {
                    $container->make('events')->dispatch($event);
                } catch (\Throwable $throwable) {
                    // both told: fixing the copy alone would leave the publication of the application undone
                    throw $failure instanceof \Throwable ? new \RuntimeException(\sprintf('%s A listener of CheckpointCreatedEvent failed too: %s', $failure->getMessage(), $throwable->getMessage()), 0, $failure) : $throwable;
                }

                if ($failure instanceof \Throwable) {
                    throw $failure;
                }
            });

            return $dispatcher;
        });

        // 2. Default UserProvider and SecurityProvider
        $this->app->singleton(UserProvider::class, fn (): UserProvider => new UserProvider(
            $this->resolveCallable($this->app->make('config')->get('auditor.impersonator_resolver'), 'impersonator_resolver')
        ));
        $this->app->singleton(SecurityProvider::class, static fn (): SecurityProvider => new SecurityProvider());

        // 3. Default RoleChecker (receives container, NOT EloquentProvider, to avoid circular dependency)
        $this->app->singleton(RoleChecker::class, fn (): RoleChecker => new RoleChecker($this->app));

        // 4. Auditor core Configuration
        $this->app->singleton(AuditorConfiguration::class, function (): AuditorConfiguration {
            $config = $this->app->make('config')->get('auditor');

            $coreConfig = new AuditorConfiguration([
                // "off", "no" or "0" from the environment disable auditing; an unreadable value leaves it on
                'enabled' => filter_var($config['enabled'] ?? true, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
                'timezone' => $this->timezone($config['timezone'] ?? null),
            ]);

            $coreConfig->setUserProvider($this->resolveCallable($config['user_provider'] ?? null, 'user_provider') ?? $this->app->make(UserProvider::class));

            $securityProvider = $this->resolveCallable($config['security_provider'] ?? null, 'security_provider') ?? $this->app->make(SecurityProvider::class);
            if (true === filter_var($config['anonymize_ip'] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE)) {
                $securityProvider = new IpAnonymizingSecurityProvider($securityProvider);
            }

            $coreConfig->setSecurityProvider($securityProvider);
            $coreConfig->setRoleChecker($this->resolveCallable($config['role_checker'] ?? null, 'role_checker') ?? $this->app->make(RoleChecker::class));

            $extraDataProvider = $this->resolveCallable($config['extra_data_provider'] ?? null, 'extra_data_provider');
            if (null !== $extraDataProvider) {
                $coreConfig->setExtraDataProvider($extraDataProvider);
            }

            return $coreConfig;
        });

        // Blame contexts: the stack of the core configuration, the console and the queue
        $this->app->singleton(BlameContextStack::class, fn (): BlameContextStack => $this->app->make(AuditorConfiguration::class)->getBlameContextStack());
        $this->app->singleton(AgentBlame::class, fn (): AgentBlame => new AgentBlame($this->app->make(BlameContextStack::class)));
        $this->app->singleton(ConsoleBlame::class, fn (): ConsoleBlame => new ConsoleBlame(
            $this->app->make(AuditorConfiguration::class),
            $this->app->make(QueueBlame::class),
            $this->app,
        ));
        $this->app->singleton(QueueBlame::class, fn (): QueueBlame => new QueueBlame(
            $this->app->make(AuditorConfiguration::class),
            false !== filter_var($this->app->make('config')->get('auditor.blame_job_dispatcher', true), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),
        ));

        // 5. Auditor core (uses Symfony EventDispatcher, NOT illuminate/events)
        $this->app->singleton(Auditor::class, fn (): Auditor => new Auditor(
            $this->app->make(AuditorConfiguration::class),
            $this->app->make(EventDispatcher::class)
        ));

        // 6. EloquentProvider Configuration
        $this->app->singleton(EloquentProviderConfiguration::class, function (): EloquentProviderConfiguration {
            $config = $this->app->make('config')->get('auditor');
            $viewer = self::viewerOptions($config['viewer'] ?? false);
            $integrity = self::integrityOptions($config['integrity'] ?? null);
            $directQueries = self::directQueriesOptions($config);

            return new EloquentProviderConfiguration([
                'table_prefix' => (string) ($config['table_prefix'] ?? ''),
                'table_suffix' => (string) ($config['table_suffix'] ?? '_audit'),
                'ignored_columns' => $this->ignoredColumns($config['ignored_columns'] ?? []),
                'ignored_columns_resolver' => $this->resolveCallable($config['ignored_columns_resolver'] ?? null, 'ignored_columns_resolver'),
                'entity_label_resolver' => $this->resolveCallable($config['entity_label_resolver'] ?? null, 'entity_label_resolver'),
                'root_resolver' => $this->resolveCallable($config['root_resolver'] ?? null, 'root_resolver'),
                'read_scope' => $this->resolveCallable($config['read_scope'] ?? null, 'read_scope'),
                'full_snapshot_on_remove' => true === filter_var($config['full_snapshot_on_remove'] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),
                'skip_disabled_entities' => true === filter_var($config['skip_disabled_entities'] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),
                'batch_size' => $this->batchSize($config['batch_size'] ?? null),
                'compression' => true === filter_var($config['compression'] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),
                'direct_queries' => $directQueries['mode'],
                'direct_queries_max_rows' => $directQueries['max_rows'],
                'direct_queries_unsupported' => $directQueries['unsupported'],
                'entities' => $this->auditedEntities($config),
                'viewer' => ['enabled' => $viewer['enabled'], 'page_size' => $viewer['page_size']],
                'storage_mapper' => $config['storage_mapper'] ?? null,
                // An empty AUDITOR_MASK_SECRET means no secret, as a missing one
                'mask_secret' => \is_string($config['mask_secret'] ?? null) && '' !== $config['mask_secret'] ? $config['mask_secret'] : null,
                'integrity' => $integrity['enabled'],
                'integrity_signing_key' => $integrity['signing_key'],
                'integrity_verify_keys' => $integrity['verify_keys'],
                'integrity_timestamp_authorities' => $this->timestampAuthorities($integrity['timestamp']['authorities']),
                'integrity_timestamp_trusted_certificates' => $integrity['timestamp']['trusted_certificates'],
                'integrity_timestamp_untrusted_certificates' => $integrity['timestamp']['untrusted_certificates'],
            ]);
        });

        // 7. EloquentProvider
        $this->app->singleton(EloquentProvider::class, function (): EloquentProvider {
            $provider = new EloquentProvider(
                $this->app->make(EloquentProviderConfiguration::class)
            );
            $provider->setAuditor($this->app->make(Auditor::class));
            $provider->setDiffLabelResolverLocator(new DiffLabelResolverLocator());

            $config = $this->app->make('config')->get('auditor');
            $provider->setLogger(new ChannelLogger(self::directQueriesOptions($config)['log_channel']));

            // Register storage service
            $storageConnectionName = $config['storage_connection'] ?? $config['connection'] ?? null;
            $storageConnection = null !== $storageConnectionName
                ? DB::connection($storageConnectionName)
                : DB::connection();
            $storageService = new StorageService('default', $storageConnection);
            $provider->registerStorageService($storageService);

            // Register auditing service
            $auditingConnectionName = $config['connection'] ?? null;
            $auditingConnection = null !== $auditingConnectionName
                ? DB::connection($auditingConnectionName)
                : DB::connection();
            $auditingService = new AuditingService('default', $auditingConnection);
            $provider->registerAuditingService($auditingService);

            // Register with Auditor core
            $this->app->make(Auditor::class)->registerProvider($provider);

            return $provider;
        });

        // 8. SchemaManager
        $this->app->singleton(SchemaManager::class, fn (): SchemaManager => new SchemaManager(
            $this->app->make(EloquentProvider::class)
        ));

        // 9. Reader
        $this->app->singleton(Reader::class, fn (): Reader => new Reader(
            $this->app->make(EloquentProvider::class)
        ));

        // 10. 'auditor' alias → Auditor
        $this->app->alias(Auditor::class, 'auditor');

        $this->registerViewerServices();
        $this->registerMcpServices();

        // The "auditor" tab of Laravel Debugbar, when it is installed. It reads this option when it boots, after every
        // package has registered; "debugbar.collectors.auditor" turns the tab off
        if (class_exists(LaravelDebugbar::class)) {
            $config = $this->app->make('config');
            $config->set('debugbar.custom_collectors', (array) $config->get('debugbar.custom_collectors', []) + [AuditorCollectorProvider::class => true]);
        }
    }

    public function boot(): void
    {
        // Force eager resolution of EloquentProvider so it registers itself with Auditor.
        // Must happen in boot() (after register() completes) to avoid circular dependency issues.
        $this->app->make(EloquentProvider::class);

        // Publish config
        $this->publishes([
            __DIR__.'/../config/auditor.php' => $this->app->configPath('auditor.php'),
        ], 'auditor-config');

        // Publish views
        $this->publishes([
            __DIR__.'/../resources/views' => $this->app->resourcePath('views/vendor/auditor'),
        ], 'auditor-views');

        // Load views and translations
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'auditor');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'auditor');

        // Publish the translations and the compiled CSS and JavaScript of the viewer
        $this->publishes([
            __DIR__.'/../lang' => $this->app->langPath('vendor/auditor'),
        ], 'auditor-translations');
        $this->publishes([
            __DIR__.'/../resources/dist' => $this->app->publicPath('vendor/auditor'),
        ], ['auditor-assets', 'laravel-assets']);

        // <x-auditor::history>: the history of a model in the pages of the application
        $this->app->make('blade.compiler')->componentNamespace('DH\AuditorLaravel\View\Components', 'auditor');

        // $auditor in the views of the package: the counterpart of the Twig functions of auditor-bundle
        $this->app->make('view')->composer('auditor::*', fn (View $view) => $view->with('auditor', $this->app->make(ViewerHelpers::class)));

        $config = $this->app->make('config')->get('auditor');

        // The options of the MCP server are checked at boot
        $mcp = self::mcpOptions($config['mcp'] ?? null);
        if ($mcp['enabled']) {
            self::assertMcpIsInstalled($mcp['http']['enabled']);
        }

        if (!$this->hasDeferredRoutes) {
            $this->loadRoutes();
        }

        // Register Artisan commands
        if ($this->app->runningInConsole()) {
            $this->commands([
                UpdateSchemaCommand::class,
                CleanAuditLogsCommand::class,
                InstallCommand::class,
                CacheModelsCommand::class,
                ClearModelsCommand::class,
                RebuildRootsCommand::class,
                RevertCommand::class,
                SnapshotCommand::class,
                ExportAuditLogsCommand::class,
                ClearActivityCacheCommand::class,
                VerifyAuditLogsCommand::class,
                CreateCheckpointCommand::class,
                GenerateIntegrityKeyCommand::class,
                AdoptAuditLogsCommand::class,
                DoctorCommand::class,
            ]);

            if ($mcp['enabled']) {
                $this->commands([McpServerCommand::class]);
            }
        }

        // Scheduled pruning: the retention policies of the models only, as auditor-bundle's scheduled run
        $schedule = self::retentionOptions($config['retention'] ?? null)['schedule'];
        if (null !== $schedule) {
            $this->callAfterResolving(Schedule::class, static function (Schedule $scheduler) use ($schedule): void {
                $scheduler->command(CleanAuditLogsCommand::class, ['--policies', '--force', '--isolated'])
                    ->cron($schedule)
                    ->description('Prune the audit entries (auditor retention)')
                ;
            });
        }

        // Scheduled seals: a signed checkpoint of the last entry of each chained audit table, as auditor-bundle's
        $integrity = self::integrityOptions($config['integrity'] ?? null);
        $sealSchedule = $integrity['schedule'];
        if (null !== $sealSchedule) {
            $this->callAfterResolving(Schedule::class, static function (Schedule $scheduler) use ($sealSchedule): void {
                $scheduler->command(CreateCheckpointCommand::class, ['--isolated'])
                    ->cron($sealSchedule)
                    ->description('Seal the chained audit tables (auditor integrity)')
                ;
            });
        }

        // Scheduled verifications: a ChainVerifiedEvent per table, as auditor-bundle's (against the anchored copy)
        $verifySchedule = $integrity['verify']['schedule'];
        if (null !== $verifySchedule) {
            $parameters = ['--dispatch-events'];
            if ($integrity['verify']['from_last_seal']) {
                $parameters[] = '--from-last-seal';
            }

            if (!$integrity['verify']['record']) {
                $parameters[] = '--no-record';
            }

            if (null !== $integrity['anchor']['path']) {
                $parameters['--anchor'] = $integrity['anchor']['path'];
            }

            $this->callAfterResolving(Schedule::class, static function (Schedule $scheduler) use ($verifySchedule, $parameters): void {
                $scheduler->command(VerifyAuditLogsCommand::class, $parameters)
                    ->cron($verifySchedule)
                    ->description('Verify the chained audit tables (auditor integrity)')
                ;
            });
        }

        // "php artisan optimize" caches the discovered models, "optimize:clear" removes them
        $this->optimizes(optimize: 'auditor:cache', clear: 'auditor:clear');

        $events = $this->app['events'];

        // The audit tables follow the configuration of the models, not the migrations: update them after "migrate"
        if (false !== filter_var($config['update_schema_on_migrate'] ?? true, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE)) {
            $this->app->singleton(UpdateSchemaAfterMigrations::class);
            $events->listen(CommandStarting::class, [UpdateSchemaAfterMigrations::class, 'onCommandStarting']);
            $events->listen(CommandFinished::class, [UpdateSchemaAfterMigrations::class, 'onCommandFinished']);
            $events->listen([MigrationsEnded::class, NoPendingMigrations::class], [UpdateSchemaAfterMigrations::class, 'onMigrations']);
        }

        // An Artisan command is blamed for its changes
        $events->listen(CommandStarting::class, [ConsoleBlame::class, 'onCommandStarting']);
        $events->listen(CommandFinished::class, [ConsoleBlame::class, 'onCommandFinished']);

        // A queued job is blamed on the user who dispatched it
        $events->listen(ContextDehydrating::class, fn (ContextDehydrating $event) => $this->app->make(QueueBlame::class)->onContextDehydrating($event->context));
        $events->listen(JobProcessing::class, function (JobProcessing $event): void {
            // A job of the "sync" connection runs inside the code that dispatched it
            if ($event->job instanceof SyncJob) {
                return;
            }

            // Long-running workers must not carry over stale prepared statements nor pending buffers
            $this->app->make(EloquentProvider::class)->reset();
            // An agent whose stream the previous job stopped reading does not tell its end
            $this->app->make(AgentBlame::class)->reset();
            // Laravel has hydrated the Context of the job before (its listener is registered first)
            $this->app->make(QueueBlame::class)->onJobProcessing($event, $this->app->make(ContextRepository::class));
        });
        $events->listen([JobProcessed::class, JobExceptionOccurred::class, JobFailed::class], [QueueBlame::class, 'onJobEnded']);

        // The tool of an AI agent is blamed for its changes, with the user the agent acts for (Laravel AI is optional:
        // these events are only dispatched when it is installed)
        $events->listen([PromptingAgent::class, StreamingAgent::class], [AgentBlame::class, 'onAgentStarting']);
        $events->listen(InvokingTool::class, [AgentBlame::class, 'onInvokingTool']);
        $events->listen([ToolInvoked::class, ToolFailed::class], [AgentBlame::class, 'onToolEnded']);
        $events->listen([AgentPrompted::class, AgentStreamed::class, AgentFailed::class], [AgentBlame::class, 'onAgentEnded']);

        // Octane: nothing of an operation leaks into the next one (the class names are strings: Octane is optional)
        $events->listen(self::OCTANE_OPERATIONS, function (): void {
            $this->app->make(EloquentProvider::class)->reset();
            $this->app->make(BlameContextStack::class)->reset();
            $this->app->make(AgentBlame::class)->reset();
        });
    }

    /**
     * Leaves the routes of the viewer and of the MCP endpoint to a package that sets their options once other packages
     * have booted (auditor-filament): it calls loadRoutes() then. To be called before this provider boots.
     */
    public function deferRoutes(): void
    {
        $this->hasDeferredRoutes = true;
    }

    /**
     * Registers the routes of the viewer and of the MCP endpoint, when they are enabled.
     */
    public function loadRoutes(): void
    {
        $config = $this->app->make('config');
        $mcp = self::mcpOptions($config->get('auditor.mcp'));

        // before the viewer routes, whose pages of a model would take "mcp"
        if ($mcp['enabled'] && $mcp['http']['enabled']) {
            $this->loadRoutesFrom(__DIR__.'/../routes/mcp.php');
        }

        if (self::viewerOptions($config->get('auditor.viewer', false))['enabled']) {
            $this->loadRoutesFrom(__DIR__.'/../routes/auditor.php');
        }
    }

    /**
     * The "integrity" options (hash chain and signed checkpoints, off by default): "enabled", "signing_key" (base64
     * Ed25519 secret key, see audit:integrity:keygen), "verify_keys" (base64 public keys of the former signing keys: a
     * list, or a comma-separated string, as an environment value) and "checkpoint.schedule", a cron expression that
     * schedules audit:checkpoint (it needs the signing key). A boolean is "enabled" alone; null or an empty string (an
     * environment variable set to nothing) turn an option off. The keys themselves are checked by the provider.
     * "timestamp" lists the RFC 3161 authorities that timestamp the checkpoints (URLs, "{url, policy, name}" or
     * "{class}": a TimestampAuthorityInterface built by the container; a comma-separated string of URLs from the
     * environment) and the certificates their tokens are verified with; "anchor" the file the checkpoints are copied to
     * and the other publishers (CheckpointPublisherInterface classes); "verify" the cron expression that schedules
     * audit:verify, "from_last_seal" and "record" (on by default: each verification stores a record, which the
     * viewer shows; false runs it with --no-record).
     *
     * @return IntegrityOptions
     *
     * @throws \InvalidArgumentException
     */
    public static function integrityOptions(mixed $integrity): array
    {
        $normalized = [
            'enabled' => false,
            'signing_key' => null,
            'verify_keys' => [],
            'schedule' => null,
            'timestamp' => ['authorities' => [], 'trusted_certificates' => [], 'untrusted_certificates' => []],
            'anchor' => ['path' => null, 'publishers' => []],
            'verify' => ['schedule' => null, 'from_last_seal' => false, 'record' => true],
        ];
        if (null === $integrity || \is_bool($integrity) || \is_string($integrity)) {
            $enabled = null === $integrity ? false : filter_var($integrity, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if (null === $enabled) {
                throw new \InvalidArgumentException(\sprintf('The "auditor.integrity" option must be a boolean or an array with the "enabled", "signing_key", "verify_keys", "checkpoint", "timestamp", "anchor" and "verify" keys; "%s" given.', $integrity));
            }

            $normalized['enabled'] = $enabled;

            return $normalized;
        }

        if (!\is_array($integrity)) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.integrity" option must be a boolean or an array with the "enabled", "signing_key", "verify_keys", "checkpoint", "timestamp", "anchor" and "verify" keys; %s given.', get_debug_type($integrity)));
        }

        $unknown = array_diff(\array_map(\strval(...), array_keys($integrity)), ['enabled', 'signing_key', 'verify_keys', 'checkpoint', 'timestamp', 'anchor', 'verify']);
        if ([] !== $unknown) {
            throw new \InvalidArgumentException(\sprintf('Unknown "auditor.integrity" option(s) "%s"; allowed options are "enabled", "signing_key", "verify_keys", "checkpoint", "timestamp", "anchor" and "verify".', implode('", "', $unknown)));
        }

        $enabled = $integrity['enabled'] ?? false;
        $enabled = \is_bool($enabled) || \is_string($enabled) || \is_int($enabled) ? filter_var($enabled, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) : null;
        if (null === $enabled) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.integrity.enabled" option must be a boolean; %s given.', get_debug_type($integrity['enabled'])));
        }

        $normalized['enabled'] = $enabled;

        $signingKey = $integrity['signing_key'] ?? null;
        $signingKey = '' === $signingKey ? null : $signingKey;
        if (null !== $signingKey && !\is_string($signingKey)) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.integrity.signing_key" option must be a base64 Ed25519 secret key (see "php artisan audit:integrity:keygen"); %s given.', get_debug_type($signingKey)));
        }

        $normalized['signing_key'] = $signingKey;

        $verifyKeys = $integrity['verify_keys'] ?? [];
        if (\is_string($verifyKeys)) {
            $verifyKeys = array_values(array_filter(\array_map(mb_trim(...), explode(',', $verifyKeys)), static fn (string $key): bool => '' !== $key));
        }

        if (!\is_array($verifyKeys) || !array_is_list($verifyKeys) || array_any($verifyKeys, static fn (mixed $key): bool => !\is_string($key) || '' === $key)) {
            throw new \InvalidArgumentException('The "auditor.integrity.verify_keys" option must be a list of base64 Ed25519 public keys, or a comma-separated string of them.');
        }

        /** @var list<string> $verifyKeys */
        $normalized['verify_keys'] = $verifyKeys;

        $checkpoint = $integrity['checkpoint'] ?? [];
        if (!\is_array($checkpoint) || [] !== array_diff(\array_map(\strval(...), array_keys($checkpoint)), ['schedule'])) {
            throw new \InvalidArgumentException('The "auditor.integrity.checkpoint" option must be an array with a "schedule" key.');
        }

        $schedule = $checkpoint['schedule'] ?? null;
        $schedule = '' === $schedule ? null : $schedule;
        if (null !== $schedule && (!\is_string($schedule) || !CronExpression::isValidExpression($schedule))) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.integrity.checkpoint.schedule" option must be a cron expression, such as "*/10 * * * *" or "@hourly"; %s given.', \is_string($schedule) ? '"'.$schedule.'"' : get_debug_type($schedule)));
        }

        // a seal is signed: refused here rather than at its first run
        if (null !== $schedule && null === $signingKey) {
            throw new \InvalidArgumentException('The "auditor.integrity.checkpoint.schedule" option needs "auditor.integrity.signing_key": checkpoints are signed.');
        }

        $normalized['schedule'] = $schedule;
        $normalized['timestamp'] = self::timestampOptions($integrity['timestamp'] ?? []);
        $normalized['anchor'] = self::anchorOptions($integrity['anchor'] ?? []);

        $verify = $integrity['verify'] ?? [];
        if (!\is_array($verify) || [] !== array_diff(\array_map(\strval(...), array_keys($verify)), ['schedule', 'from_last_seal', 'record'])) {
            throw new \InvalidArgumentException('The "auditor.integrity.verify" option must be an array with the "schedule", "from_last_seal" and "record" keys.');
        }

        $verifySchedule = $verify['schedule'] ?? null;
        $verifySchedule = '' === $verifySchedule ? null : $verifySchedule;
        if (null !== $verifySchedule && (!\is_string($verifySchedule) || !CronExpression::isValidExpression($verifySchedule))) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.integrity.verify.schedule" option must be a cron expression, such as "0 3 * * *" or "@daily"; %s given.', \is_string($verifySchedule) ? '"'.$verifySchedule.'"' : get_debug_type($verifySchedule)));
        }

        $fromLastSeal = $verify['from_last_seal'] ?? false;
        $fromLastSeal = \is_bool($fromLastSeal) || \is_string($fromLastSeal) || \is_int($fromLastSeal) ? filter_var($fromLastSeal, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) : null;
        if (null === $fromLastSeal) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.integrity.verify.from_last_seal" option must be a boolean; %s given.', \is_string($verify['from_last_seal']) ? '"'.$verify['from_last_seal'].'"' : get_debug_type($verify['from_last_seal'])));
        }

        // an empty environment value is the default, not false
        $record = '' === ($verify['record'] ?? '') ? true : $verify['record'];
        $record = \is_bool($record) || \is_string($record) || \is_int($record) ? filter_var($record, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) : null;
        if (null === $record) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.integrity.verify.record" option must be a boolean; %s given.', \is_string($verify['record']) ? '"'.$verify['record'].'"' : get_debug_type($verify['record'])));
        }

        $normalized['verify'] = ['schedule' => $verifySchedule, 'from_last_seal' => $fromLastSeal, 'record' => $record];

        return $normalized;
    }

    /**
     * The options of the direct queries, the INSERT, UPDATE and DELETE statements that change audited models without their
     * events: "direct_queries" ("ignore", "warn" or "audit"; false is "ignore"), "direct_queries_max_rows" (a positive
     * integer, digits accepted), "direct_queries_unsupported" ("throw" or "log") and "direct_queries_log_channel" (null:
     * the default channel). Null and an empty string (an environment variable set to nothing) mean the default.
     *
     * @param array<mixed> $config the "auditor" configuration
     *
     * @return array{mode: string, max_rows: int<1, max>, unsupported: string, log_channel: null|string}
     *
     * @throws \InvalidArgumentException
     */
    public static function directQueriesOptions(array $config): array
    {
        $maxRows = $config['direct_queries_max_rows'] ?? '';
        $maxRows = '' === $maxRows ? 1_000 : $maxRows;
        // leading zeros are accepted, a number over PHP_INT_MAX is not
        if (\is_string($maxRows) && ctype_digit($maxRows) && (string) (int) $maxRows === mb_ltrim($maxRows, '0')) {
            $maxRows = (int) $maxRows;
        }

        if (!\is_int($maxRows) || $maxRows < 1) {
            throw new \InvalidArgumentException('The "auditor.direct_queries_max_rows" option must be an integer greater than or equal to 1.');
        }

        $unsupported = $config['direct_queries_unsupported'] ?? '';
        $unsupported = '' === $unsupported ? EloquentProviderConfiguration::DIRECT_QUERIES_UNSUPPORTED_THROW : $unsupported;
        $unsupported = \is_string($unsupported) ? mb_strtolower(mb_trim($unsupported)) : null;
        if (!\in_array($unsupported, [EloquentProviderConfiguration::DIRECT_QUERIES_UNSUPPORTED_THROW, EloquentProviderConfiguration::DIRECT_QUERIES_UNSUPPORTED_LOG], true)) {
            throw new \InvalidArgumentException('The "auditor.direct_queries_unsupported" option must be "throw" or "log".');
        }

        $channel = $config['direct_queries_log_channel'] ?? '';
        if (!\is_string($channel)) {
            throw new \InvalidArgumentException('The "auditor.direct_queries_log_channel" option must be the name of a channel of config/logging.php, or null.');
        }

        return [
            'mode' => self::directQueriesMode($config['direct_queries'] ?? null, '"auditor.direct_queries" option') ?? EloquentProviderConfiguration::DIRECT_QUERIES_IGNORE,
            'max_rows' => $maxRows,
            'unsupported' => $unsupported,
            'log_channel' => '' === $channel ? null : $channel,
        ];
    }

    /**
     * The "retention" options: "schedule", a cron expression ("0 3 * * *", "@daily") that schedules audit:clean
     * --policies, and "default_max_age", the ISO 8601 duration of the entries kept by that run for the models without
     * "max_age". Null or an empty string (an environment variable set to nothing) turn them off.
     *
     * @return array{schedule: null|string, default_max_age: null|string}
     *
     * @throws \InvalidArgumentException
     */
    public static function retentionOptions(mixed $retention): array
    {
        $retention ??= [];

        if (!\is_array($retention)) {
            throw new \InvalidArgumentException('The "auditor.retention" option must be an array with the "schedule" and "default_max_age" keys.');
        }

        $schedule = $retention['schedule'] ?? null;
        $schedule = '' === $schedule ? null : $schedule;
        if (null !== $schedule && (!\is_string($schedule) || !CronExpression::isValidExpression($schedule))) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.retention.schedule" option must be a cron expression, such as "0 3 * * *" or "@daily"; %s given.', \is_string($schedule) ? '"'.$schedule.'"' : get_debug_type($schedule)));
        }

        $defaultMaxAge = $retention['default_max_age'] ?? null;
        $defaultMaxAge = '' === $defaultMaxAge ? null : $defaultMaxAge;
        if (null !== $defaultMaxAge && (!\is_string($defaultMaxAge) || !self::retentionPolicy($defaultMaxAge, null) instanceof RetentionPolicy)) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.retention.default_max_age" option must be an ISO 8601 duration greater than zero, such as "P12M"; %s given.', \is_string($defaultMaxAge) ? '"'.$defaultMaxAge.'"' : get_debug_type($defaultMaxAge)));
        }

        return ['schedule' => $schedule, 'default_max_age' => $defaultMaxAge];
    }

    /**
     * The viewer options as the provider, the routes and the controller read them. Values read from the environment
     * are strings ("1", "0", "on"...), and a published config may set `'viewer' => true` or leave keys out: cast them
     * and fill in the defaults here, as auditor-bundle normalizes its configuration before the Doctrine provider
     * reads it.
     *
     * @return array{enabled: bool, page_size: int, middleware: list<string>, prefix: string, domain: ?string, layout: string, cache: array{enabled: bool, store: ?string, ttl: int}, activity_graph: array{enabled: bool, days: int, layout: string, cache: array{enabled: bool, store: ?string, ttl: int}}, access_log: array{enabled: bool, channel: ?string}, integrity: bool, revert_ability: ?string}
     */
    public static function viewerOptions(mixed $viewer): array
    {
        if (!\is_array($viewer)) {
            $viewer = ['enabled' => $viewer];
        }

        $pageSize = filter_var($viewer['page_size'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $middleware = $viewer['middleware'] ?? ['web', 'auth'];
        $prefix = $viewer['prefix'] ?? 'audit';
        $graph = self::activityGraphOptions($viewer['activity_graph'] ?? []);

        return [
            'enabled' => self::bool($viewer['enabled'] ?? false, false),
            'page_size' => \is_int($pageSize) ? $pageSize : Reader::PAGE_SIZE,
            'middleware' => \is_array($middleware) ? array_values(array_filter($middleware, \is_string(...))) : [],
            'prefix' => \is_string($prefix) ? $prefix : 'audit',
            'domain' => self::viewerDomain($viewer['domain'] ?? null),
            'layout' => self::viewerLayout($viewer['layout'] ?? null),
            'cache' => self::viewerCacheOptions($viewer['cache'] ?? null, $graph['cache']),
            'activity_graph' => $graph,
            'access_log' => self::accessLogOptions($viewer['access_log'] ?? null),
            'integrity' => self::viewerIntegrity($viewer['integrity'] ?? null),
            'revert_ability' => self::revertAbility($viewer['revert_ability'] ?? null),
        ];
    }

    /**
     * The access log of the viewer and of the export: off by default, written to a log channel of the "logging"
     * config (null for the default one). A boolean or an environment value ("1", "off"…) turns it on or off.
     *
     * @return array{enabled: bool, channel: ?string}
     */
    public static function accessLogOptions(mixed $accessLog): array
    {
        $accessLog = \is_array($accessLog) ? $accessLog : ['enabled' => $accessLog];
        $channel = $accessLog['channel'] ?? null;

        return [
            'enabled' => self::bool($accessLog['enabled'] ?? false, false),
            'channel' => \is_string($channel) && '' !== $channel ? $channel : null,
        ];
    }

    /**
     * The cache of the viewer (counts, filter lists and activity graph): on by default, 300 seconds in the default
     * cache store (a cache store name of the "cache" config, null for the default one). A boolean or an environment
     * value ("0", "off"…) turns it on or off. A key left out, null or unreadable takes its value from $defaults: the
     * "viewer.activity_graph.cache" option, where these options were up to 1.2.
     *
     * @param array{enabled: bool, store: ?string, ttl: int} $defaults
     *
     * @return array{enabled: bool, store: ?string, ttl: int}
     */
    public static function viewerCacheOptions(mixed $cache, array $defaults = ['enabled' => true, 'store' => null, 'ttl' => 300]): array
    {
        $cache = \is_array($cache) ? $cache : ['enabled' => $cache];
        $ttl = filter_var($cache['ttl'] ?? null, FILTER_VALIDATE_INT);
        $store = $cache['store'] ?? null;

        return [
            'enabled' => self::bool($cache['enabled'] ?? $defaults['enabled'], $defaults['enabled']),
            'store' => \is_string($store) && '' !== $store ? $store : $defaults['store'],
            'ttl' => \is_int($ttl) ? max(0, $ttl) : $defaults['ttl'],
        ];
    }

    /**
     * The activity graph of the viewer home page, as auditor-bundle normalizes it: on by default, 1 to 30 days, a
     * "bottom" or "inline" layout, its data kept 300 seconds in the default cache store (a cache store name of the
     * "cache" config, null for the default one). A null option keeps the defaults; a boolean or an environment value
     * ("0", "off"…) turns the graph, or its cache, on or off.
     *
     * @return array{enabled: bool, days: int, layout: string, cache: array{enabled: bool, store: ?string, ttl: int}}
     */
    public static function activityGraphOptions(mixed $graph): array
    {
        // null (a key left empty) keeps the defaults; true, false or an environment value turns it on or off
        $graph = \is_array($graph) ? $graph : (null === $graph ? [] : ['enabled' => $graph]);
        $cache = $graph['cache'] ?? [];
        $cache = \is_array($cache) ? $cache : ['enabled' => $cache];

        $days = filter_var($graph['days'] ?? null, FILTER_VALIDATE_INT);
        $ttl = filter_var($cache['ttl'] ?? null, FILTER_VALIDATE_INT);
        $layout = $graph['layout'] ?? null;
        $store = $cache['store'] ?? null;

        return [
            'enabled' => self::bool($graph['enabled'] ?? true, true),
            'days' => \is_int($days) ? max(1, min(30, $days)) : 30,
            'layout' => \in_array($layout, ['bottom', 'inline'], true) ? $layout : 'bottom',
            'cache' => [
                'enabled' => self::bool($cache['enabled'] ?? true, true),
                'store' => \is_string($store) && '' !== $store ? $store : null,
                'ttl' => \is_int($ttl) ? max(0, $ttl) : 300,
            ],
        ];
    }

    /**
     * The "mcp" options, as auditor-bundle validates its "dh_auditor.mcp" tree: "enabled" and "http.enabled" read as
     * booleans (environment values included, off by default), the limits as integers (digit strings accepted), the
     * privacy switches as booleans, "redacted_fields" as a list of field names, "http.middleware" as a list of
     * middleware, "http.guard" as a guard ("sanctum" by default, null for the default guard), "required_ability" as a
     * Gate ability or null (the "viewAudit" ability when the application defines it, any authenticated user
     * otherwise), "log_channel" as a log channel or null (no log). "options" are the options of DH\Auditor\Mcp\Options, checked here.
     *
     * @return array{enabled: bool, options: array{default_limit: int, max_limit: int, max_diff_entries: int, max_value_length: int, expose_ip: bool, expose_username: bool, expose_extra_data: bool, redacted_fields: list<string>, value_search: bool, integrity_status: bool}, log_channel: ?string, http: array{enabled: bool, middleware: list<string>, guard: ?string, required_ability: ?string}}
     *
     * @throws \InvalidArgumentException
     */
    public static function mcpOptions(mixed $mcp): array
    {
        $mcp = \is_array($mcp) ? $mcp : ['enabled' => $mcp];
        $http = $mcp['http'] ?? [];
        $http = \is_array($http) ? $http : ['enabled' => $http];

        $redacted = $mcp['redacted_fields'] ?? [];
        if (!\is_array($redacted) || array_any($redacted, static fn (mixed $field): bool => !\is_string($field) || '' === $field)) {
            throw new \InvalidArgumentException('The "auditor.mcp.redacted_fields" option must be a list of field names, such as "email" or "App\Models\User::phone".');
        }

        $middleware = $http['middleware'] ?? ['api'];
        if (!\is_array($middleware) || array_any($middleware, static fn (mixed $name): bool => !\is_string($name) || '' === $name)) {
            throw new \InvalidArgumentException('The "auditor.mcp.http.middleware" option must be a list of middleware, such as ["api", "throttle:api"].');
        }

        $guard = \array_key_exists('guard', $http) ? $http['guard'] : 'sanctum';
        if (null !== $guard && !\is_string($guard)) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.mcp.http.guard" option must be the name of a guard, or null for the default one; %s given.', get_debug_type($guard)));
        }

        $ability = $http['required_ability'] ?? null;
        if (null !== $ability && '' !== $ability && !\is_string($ability)) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.mcp.http.required_ability" option must be the name of a Gate ability, or null for any authenticated user; %s given.', get_debug_type($ability)));
        }

        $channel = $mcp['log_channel'] ?? null;
        if (null !== $channel && !\is_string($channel)) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.mcp.log_channel" option must be the name of a log channel, or null; %s given.', get_debug_type($channel)));
        }

        $options = [
            'default_limit' => self::mcpInt($mcp, 'default_limit', 20, 1),
            'max_limit' => self::mcpInt($mcp, 'max_limit', 100, 1),
            'max_diff_entries' => self::mcpInt($mcp, 'max_diff_entries', 500, 1),
            'max_value_length' => self::mcpInt($mcp, 'max_value_length', 500, 0),
            'expose_ip' => self::mcpBool($mcp, 'expose_ip', false),
            'expose_username' => self::mcpBool($mcp, 'expose_username', true),
            'expose_extra_data' => self::mcpBool($mcp, 'expose_extra_data', false),
            'redacted_fields' => array_values($redacted),
            'value_search' => self::mcpBool($mcp, 'value_search', true),
            'integrity_status' => self::mcpBool($mcp, 'integrity_status', true),
        ];

        if ($options['max_limit'] < $options['default_limit']) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.mcp.max_limit" option (%d) must be at least the "auditor.mcp.default_limit" option (%d).', $options['max_limit'], $options['default_limit']));
        }

        return [
            'enabled' => self::bool($mcp['enabled'] ?? false, false),
            'options' => $options,
            'log_channel' => '' === $channel ? null : $channel,
            'http' => [
                'enabled' => self::bool($http['enabled'] ?? false, false),
                'middleware' => array_values($middleware),
                'guard' => '' === $guard ? null : $guard,
                'required_ability' => '' === $ability ? null : $ability,
            ],
        ];
    }

    /**
     * Where "auditor:cache" writes the discovered models.
     */
    public static function discoveredModelsCachePath(Application $app): string
    {
        return $app->bootstrapPath('cache/auditor.php');
    }

    /**
     * The domain of the routes of the viewer: any by default (an empty environment value too). Not a pattern: the
     * controllers would get its parameters before theirs.
     *
     * @throws \InvalidArgumentException when the value is not a host name
     */
    private static function viewerDomain(mixed $value): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }

        if (!\is_string($value) || 1 !== preg_match('~^[^\s.:/?#*{}]+(\.[^\s.:/?#*{}]+)*$~D', $value)) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.viewer.domain" option must be a host name without scheme, port nor parameter, such as "admin.example.com"; %s given.', \is_string($value) ? '"'.$value.'"' : get_debug_type($value)));
        }

        return $value;
    }

    /**
     * The view the pages of the viewer extend: the layout of the package by default (an empty environment value too).
     *
     * @throws \InvalidArgumentException when the value is not a string
     */
    private static function viewerLayout(mixed $value): string
    {
        if (null === $value || '' === $value) {
            return 'auditor::layout';
        }

        if (!\is_string($value)) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.viewer.layout" option must be the name of a view, such as "layouts.audit"; %s given.', get_debug_type($value)));
        }

        return $value;
    }

    /**
     * The Gate ability of the users who may revert an action from its page; null (the default): the viewer writes nothing.
     *
     * @throws \InvalidArgumentException when the value is not a name
     */
    private static function revertAbility(mixed $value): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }

        if (!\is_string($value)) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.viewer.revert_ability" option must be the name of a Gate ability, such as "revertAudit"; %s given.', get_debug_type($value)));
        }

        return $value;
    }

    /**
     * Whether the viewer shows the integrity of the chained tables, as the last recorded verifications left it: on by
     * default (an empty environment value too). A value that cannot be read throws rather than leave the whole-table
     * counts shown.
     *
     * @throws \InvalidArgumentException when the value is not a boolean
     */
    private static function viewerIntegrity(mixed $value): bool
    {
        $integrity = null === $value || '' === $value ? true : (\is_bool($value) || \is_string($value) || \is_int($value) ? filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) : null);
        if (null === $integrity) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.viewer.integrity" option must be a boolean; %s given.', \is_string($value) ? '"'.$value.'"' : get_debug_type($value)));
        }

        return $integrity;
    }

    /**
     * @return array{authorities: list<array{url: null|string, policy: null|string, name: null|string, class: null|string}>, trusted_certificates: list<string>, untrusted_certificates: list<string>}
     *
     * @throws \InvalidArgumentException
     */
    private static function timestampOptions(mixed $timestamp): array
    {
        $keys = ['authorities', 'trusted_certificates', 'untrusted_certificates'];
        if (!\is_array($timestamp) || [] !== array_diff(\array_map(\strval(...), array_keys($timestamp)), $keys)) {
            throw new \InvalidArgumentException('The "auditor.integrity.timestamp" option must be an array with the "authorities", "trusted_certificates" and "untrusted_certificates" keys.');
        }

        $authorities = self::stringList($timestamp['authorities'] ?? []);
        if (!\is_array($authorities) || !array_is_list($authorities)) {
            throw new \InvalidArgumentException('The "auditor.integrity.timestamp.authorities" option must be a list of URLs, of "{url, policy, name}" or of "{class}" (or a comma-separated string of URLs).');
        }

        $normalized = ['authorities' => [], 'trusted_certificates' => [], 'untrusted_certificates' => []];
        foreach ($authorities as $authority) {
            $authority = \is_string($authority) ? ['url' => $authority] : $authority;
            if (!\is_array($authority) || [] !== array_diff(\array_map(\strval(...), array_keys($authority)), ['url', 'policy', 'name', 'class'])) {
                throw new \InvalidArgumentException('The "auditor.integrity.timestamp.authorities" option must be a list of URLs, of "{url, policy, name}" or of "{class}" (or a comma-separated string of URLs).');
            }

            $entry = ['url' => null, 'policy' => null, 'name' => null, 'class' => null];
            foreach (array_keys($entry) as $key) {
                $value = $authority[$key] ?? null;
                if (null !== $value && (!\is_string($value) || '' === $value)) {
                    throw new \InvalidArgumentException(\sprintf('The "%s" of a timestamp authority of "auditor.integrity.timestamp.authorities" must be a non-empty string.', $key));
                }

                $entry[$key] = $value;
            }

            if (null !== $entry['class'] && (null !== $entry['url'] || null !== $entry['policy'] || null !== $entry['name'])) {
                throw new \InvalidArgumentException('A timestamp authority of "auditor.integrity.timestamp.authorities" given as a "class" takes no other key: the class sets them.');
            }

            if (null === $entry['class'] && null === $entry['url']) {
                throw new \InvalidArgumentException('A timestamp authority of "auditor.integrity.timestamp.authorities" needs a "url" or a "class".');
            }

            $normalized['authorities'][] = $entry;
        }

        foreach (['trusted_certificates', 'untrusted_certificates'] as $key) {
            $certificates = self::stringList($timestamp[$key] ?? []);
            if (!\is_array($certificates) || !array_is_list($certificates) || array_any($certificates, static fn (mixed $certificate): bool => !\is_string($certificate) || '' === $certificate)) {
                throw new \InvalidArgumentException(\sprintf('The "auditor.integrity.timestamp.%s" option must be a list of paths to PEM files, or a comma-separated string of them.', $key));
            }

            // relative to the base path of the application, as "anchor.path": never to the working directory
            $application = Container::getInstance();

            /** @var list<string> $certificates */
            $normalized[$key] = \array_map(static fn (string $certificate): string => !self::isAbsolutePath($certificate) && $application instanceof Application ? $application->basePath($certificate) : $certificate, $certificates);
        }

        return $normalized;
    }

    /**
     * @return array{path: null|string, publishers: list<string>}
     *
     * @throws \InvalidArgumentException
     */
    private static function anchorOptions(mixed $anchor): array
    {
        if (!\is_array($anchor) || [] !== array_diff(\array_map(\strval(...), array_keys($anchor)), ['path', 'publishers'])) {
            throw new \InvalidArgumentException('The "auditor.integrity.anchor" option must be an array with the "path" and "publishers" keys.');
        }

        $path = $anchor['path'] ?? null;
        $path = '' === $path ? null : $path;
        if (null !== $path && !\is_string($path)) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.integrity.anchor.path" option must be the path of a file; %s given.', get_debug_type($path)));
        }

        // relative to the base path of the application, so that every process writes to the same file whatever its
        // working directory
        $application = Container::getInstance();
        if (null !== $path && !self::isAbsolutePath($path) && $application instanceof Application) {
            $path = $application->basePath($path);
        }

        $publishers = $anchor['publishers'] ?? [];
        if (!\is_array($publishers) || !array_is_list($publishers) || array_any($publishers, static fn (mixed $publisher): bool => !\is_string($publisher) || !is_a($publisher, CheckpointPublisherInterface::class, true))) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.integrity.anchor.publishers" option must be a list of classes implementing %s.', CheckpointPublisherInterface::class));
        }

        /** @var list<string> $publishers */
        return ['path' => $path, 'publishers' => $publishers];
    }

    /**
     * A comma-separated string of the environment as a list; anything else as it is.
     */
    private static function stringList(mixed $value): mixed
    {
        if (\is_string($value)) {
            return array_values(array_filter(\array_map(mb_trim(...), explode(',', $value)), static fn (string $item): bool => '' !== $item));
        }

        return $value ?? [];
    }

    /**
     * The services of the viewer, also used by the views of the application (the phrases of a history, the
     * last changes of a model): bound whether the viewer is enabled or not, as auditor-bundle does.
     */
    private function registerViewerServices(): void
    {
        // the phrases of the histories are ICU messages: a Symfony translator, fed from the "auditor::history"
        // and "auditor::fields" language files, in the locale of the Laravel translator
        $this->app->singleton(HistoryTranslator::class);
        $this->app->singleton(ValueFormatter::class, fn (): ValueFormatter => new ValueFormatter($this->app->make(HistoryTranslator::class)));
        $this->app->singletonIf(FieldLabelResolverInterface::class, fn (): FieldLabelResolverInterface => new TranslatedFieldLabelResolver($this->app->make(HistoryTranslator::class)));
        $this->app->singleton(ChangeDescriberLocator::class, function (): ChangeDescriberLocator {
            $describers = $this->app->make('config')->get('auditor.change_describers', []);

            return new ChangeDescriberLocator(\is_array($describers) ? array_values($describers) : [$describers]);
        });
        $this->app->singleton(HistoryPhraser::class, fn (): HistoryPhraser => new HistoryPhraser(
            $this->app->make(HistoryTranslator::class),
            $this->app->make(FieldLabelResolverInterface::class),
            $this->app->make(ValueFormatter::class),
            $this->app->make(ChangeDescriberLocator::class),
            // read from the current container at each use: an application may bind it scoped (Octane)
            static function (): ?AuthorNameResolverInterface {
                $container = Container::getInstance();
                $resolver = $container->bound(AuthorNameResolverInterface::class) ? $container->make(AuthorNameResolverInterface::class) : null;

                return $resolver instanceof AuthorNameResolverInterface ? $resolver : null;
            },
        ));

        // the deleted objects a page names, read once per request
        $this->app->scoped(ObjectExistence::class);

        // it also holds the cache of the viewer, so it is there with the graph disabled too
        $this->app->singleton(ActivityGraphProvider::class, function (): ActivityGraphProvider {
            ['activity_graph' => $graph, 'cache' => $options] = self::viewerOptions($this->app->make('config')->get('auditor.viewer'));
            $cache = $options['enabled'] ? $this->app->make('cache')->store($options['store']) : null;

            $databaseIdentifier = new DatabaseIdentifier(
                $this->app->make(EloquentProvider::class),
                // read from the current container at each use (Octane), where the application may have switched servers
                static fn (string $connection): mixed => Container::getInstance()->make('config')->get('database.connections.'.$connection),
            );

            return new ActivityGraphProvider($graph['days'], $graph['layout'], $options['ttl'], $cache instanceof CacheRepository ? $cache : null, $graph['enabled'], $databaseIdentifier);
        });
        $this->app->singleton(Overview::class, fn (): Overview => new Overview($this->app->make(Reader::class), $this->app->make(ActivityGraphProvider::class)));
        $this->app->singleton(ObjectHistory::class, fn (): ObjectHistory => new ObjectHistory($this->app->make(Reader::class), $this->app->make(ActivityGraphProvider::class)));

        // the URL generator of Laravel holds the current request: built at each use
        $this->app->bind(AuditViewerUrlGenerator::class, function (): AuditViewerUrlGenerator {
            $viewer = self::viewerOptions($this->app->make('config')->get('auditor.viewer'));

            // without its routes when they were cached before the viewer was turned on
            $isEnabled = $viewer['enabled'] && $this->app->make('router')->has(AuditViewerUrlGenerator::ENTITY_STREAM_ROUTE);

            return new AuditViewerUrlGenerator($this->app->make(EloquentProvider::class), $this->app->make('url'), $isEnabled, null !== $viewer['domain']);
        });
        $this->app->singleton(ViewableEntity::class, fn (): ViewableEntity => new ViewableEntity($this->app->make(EloquentProvider::class)));
        $this->app->bindIf(ObjectUrlResolverInterface::class, ViewerObjectUrlResolver::class);
        // given to every view of the package (view composer): built once per request (scoped: Octane requests too)
        $this->app->scoped(ViewerHelpers::class, fn (): ViewerHelpers => new ViewerHelpers(
            $this->app->make(HistoryPhraser::class),
            $this->app->make(Reader::class),
            $this->app->make(FieldLabelResolverInterface::class),
            $this->app->make(AuditViewerUrlGenerator::class),
            $this->app->make(ViewableEntity::class),
            $this->app->make(ObjectUrlResolverInterface::class),
        ));

        // the integrity of the chained tables (a model may be chained with "integrity.enabled" off): disabled when the
        // viewer shows none (an instance, which the container keeps, where null would be built again at each request)
        $this->app->singleton(IntegrityStatuses::class, function (): IntegrityStatuses {
            $config = $this->app->make('config');
            if (!self::viewerOptions($config->get('auditor.viewer'))['integrity']) {
                return new IntegrityStatuses($this->app->make(Reader::class), false);
            }

            $integrity = self::integrityOptions($config->get('auditor.integrity'));

            // a name or a DateTimeZone, as the scheduler takes it
            $timezone = $config->get('app.schedule_timezone');
            $timezone = $timezone instanceof \DateTimeZone ? $timezone->getName() : $timezone;

            // a verification that records nothing cannot be late
            return new IntegrityStatuses($this->app->make(Reader::class), true, $integrity['verify']['record'] ? $integrity['verify']['schedule'] : null, \is_string($timezone) && '' !== $timezone ? $timezone : null);
        });

        // the gate holds the user of the request: built at each use
        $this->app->bind(ActionReverts::class, fn (): ActionReverts => new ActionReverts(
            $this->app->make(EloquentProvider::class),
            $this->app->make(GateContract::class),
            $this->app->make(HistoryPhraser::class),
            // without its route when the routes were cached before the option was set
            $this->app->make('router')->has('auditor.revert') ? self::viewerOptions($this->app->make('config')->get('auditor.viewer'))['revert_ability'] : null,
        ));
        $this->app->bind(ViewerController::class, fn (): ViewerController => new ViewerController(
            $this->app->make('view'),
            $this->app->make(Reader::class),
            $this->app->make(HistoryPhraser::class),
            $this->app->make(ObjectExistence::class),
            $this->app->make(ActivityGraphProvider::class),
            $this->app->make(IntegrityStatuses::class),
            $this->app->make(ActionReverts::class),
        ));
    }

    /**
     * The read-only MCP server: its options, the tools on the reader, with the phrases of the viewer, the audit:mcp
     * command and the controller of the HTTP endpoint. Bound only when damienharper/auditor-mcp is installed; boot()
     * refuses an enabled server without it.
     */
    private function registerMcpServices(): void
    {
        if (!class_exists(AuditTools::class)) {
            return;
        }

        $this->app->singleton(McpOptions::class, fn (): McpOptions => McpOptions::fromArray(self::mcpOptions($this->app->make('config')->get('auditor.mcp'))['options']));
        $this->app->singleton(PhraserHistoryDescriber::class, fn (): PhraserHistoryDescriber => new PhraserHistoryDescriber(
            $this->app->make(HistoryPhraser::class),
            $this->app->make(McpOptions::class),
        ));
        $this->app->singleton(AuditTools::class, fn (): AuditTools => new AuditTools(
            $this->app->make(Reader::class),
            $this->app->make(McpOptions::class),
            $this->app->make(PhraserHistoryDescriber::class),
        ));

        $logger = function (): ?LoggerInterface {
            $channel = self::mcpOptions($this->app->make('config')->get('auditor.mcp'))['log_channel'];

            return null === $channel ? null : $this->app->make('log')->channel($channel);
        };

        $this->app->bind(McpServerCommand::class, fn (): McpServerCommand => new McpServerCommand(
            $this->app->make(AuditTools::class),
            $logger(),
        ));
        $this->app->bind(McpController::class, function () use ($logger): McpController {
            $http = self::mcpOptions($this->app->make('config')->get('auditor.mcp'))['http'];

            return new McpController(
                $this->app->make(AuditTools::class),
                $this->app->make('auth'),
                $this->app->make(GateContract::class),
                $http['guard'],
                $http['required_ability'],
                $logger(),
            );
        });
    }

    /**
     * An enabled MCP server needs damienharper/auditor-mcp, and its HTTP endpoint the PSR-7 bridge.
     *
     * @throws \LogicException
     */
    private static function assertMcpIsInstalled(bool $http): void
    {
        if (!class_exists(AuditTools::class)) {
            throw new \LogicException('The MCP server needs the damienharper/auditor-mcp package: run "composer require damienharper/auditor-mcp", or set "auditor.mcp.enabled" to false.');
        }

        if ($http && (!class_exists(PsrHttpFactory::class) || !class_exists(Psr17Factory::class))) {
            throw new \LogicException('The HTTP endpoint of the MCP server needs symfony/psr-http-message-bridge and nyholm/psr7: run "composer require symfony/psr-http-message-bridge nyholm/psr7", or set "auditor.mcp.http.enabled" to false.');
        }
    }

    /**
     * An integer option of the MCP server, at least $min: an integer, or its digits read from the environment.
     *
     * @param array<mixed> $mcp
     *
     * @throws \InvalidArgumentException
     */
    private static function mcpInt(array $mcp, string $key, int $default, int $min): int
    {
        $value = $mcp[$key] ?? $default;
        if (\is_string($value) && 1 === preg_match('/^\d{1,18}$/', mb_trim($value))) {
            $value = (int) mb_trim($value);
        }

        if (!\is_int($value) || $value < $min) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.mcp.%s" option must be an integer greater than or equal to %d.', $key, $min));
        }

        return $value;
    }

    /**
     * A switch of the MCP server: a boolean, or a boolean read from the environment ("1", "off"…). An unreadable
     * value is refused rather than read as its default: these switches decide what reaches the model.
     *
     * @param array<mixed> $mcp
     *
     * @throws \InvalidArgumentException
     */
    private static function mcpBool(array $mcp, string $key, bool $default): bool
    {
        $value = $mcp[$key] ?? $default;
        $bool = \is_bool($value) ? $value : (\is_string($value) || \is_int($value) ? filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) : null);
        if (null === $bool) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.mcp.%s" option must be a boolean; %s given.', $key, get_debug_type($value)));
        }

        return $bool;
    }

    /**
     * The "entities" option, plus the models discovered with #[Auditable] in the "discover" directories (cached by
     * "auditor:cache"). A listed model keeps its options; the attributes of every model are read by the provider.
     *
     * @param array<mixed> $config
     *
     * @return array<mixed>
     */
    private function auditedEntities(array $config): array
    {
        $entities = (array) ($config['entities'] ?? []);
        foreach ($entities as $entity => $options) {
            if (\is_array($options)) {
                $entities[$entity] = $options = $this->validateColumns((string) $entity, $options);
                $this->validateDiffLabelResolvers((string) $entity, $options['diff_label_resolvers'] ?? null);
            }
        }

        $cache = self::discoveredModelsCachePath($this->app);
        $discovered = is_file($cache)
            ? (array) require $cache
            : $this->app->make(ModelDiscovery::class)->discover((array) ($config['discover'] ?? []));

        foreach ($discovered as $model) {
            if (\is_string($model) && !\array_key_exists($model, $entities)) {
                $entities[$model] = [];
            }
        }

        return $entities;
    }

    /**
     * The "ignored_columns" and "audited_columns" options of a model: arrays of column names (keys do not matter, so
     * that the result of array_diff() is accepted), or null (no column ignored, respectively every column audited);
     * its "roots" option: an array of relation paths, or null. The provider would ignore another value silently. Its
     * retention options: "max_age", an ISO 8601 duration, and "max_entries", a positive integer (digits accepted, as
     * environment values), an empty string being null.
     *
     * @param array<mixed> $options
     *
     * @return array<mixed> the options, retention options normalized
     *
     * @throws \InvalidArgumentException
     */
    private function validateColumns(string $entity, array $options): array
    {
        foreach (['ignored_columns', 'audited_columns'] as $option) {
            $columns = $options[$option] ?? null;
            if (null !== $columns && !$this->isColumnList($columns)) {
                throw new \InvalidArgumentException(\sprintf('The "%s" option of model "%s" must be an array of column names.', $option, $entity));
            }
        }

        $roots = $options['roots'] ?? null;
        if (null !== $roots && (!$this->isColumnList($roots) || !array_all($roots, $this->isRootPath(...)))) {
            throw new \InvalidArgumentException(\sprintf('The "roots" option of model "%s" must be an array of relation paths, such as "post" or "post.author".', $entity));
        }

        // the retention policy, read by audit:clean: checked here so that a typo fails at boot, not at the first run
        $maxAge = $options['max_age'] ?? null;
        $maxEntries = $options['max_entries'] ?? null;
        if ('' === $maxAge) {
            $maxAge = null;
        }

        if (\is_string($maxEntries)) {
            $maxEntries = '' === $maxEntries ? null : (ctype_digit($maxEntries) && (string) (int) $maxEntries === mb_ltrim($maxEntries, '0') ? (int) $maxEntries : $maxEntries);
        }

        if ((null !== $maxAge || null !== $maxEntries) && (
            (null !== $maxAge && !\is_string($maxAge))
            || (null !== $maxEntries && !\is_int($maxEntries))
            || !self::retentionPolicy($maxAge, $maxEntries) instanceof RetentionPolicy
        )) {
            throw new \InvalidArgumentException(\sprintf('The retention options of model "%s" are invalid: "max_age" must be an ISO 8601 duration greater than zero (such as "P12M"), "max_entries" a positive integer.', $entity));
        }

        if (\array_key_exists('max_age', $options)) {
            $options['max_age'] = $maxAge;
        }

        // chains the entries of the model whatever "auditor.integrity.enabled" (null: #[Auditable(integrity:)])
        if (null !== ($options['integrity'] ?? null) && !\is_bool($options['integrity'])) {
            throw new \InvalidArgumentException(\sprintf('The "integrity" option of model "%s" must be a boolean or null.', $entity));
        }

        // its direct queries, whatever "auditor.direct_queries" (null: #[Auditable(directQueries:)])
        if (\array_key_exists('direct_queries', $options)) {
            $options['direct_queries'] = self::directQueriesMode($options['direct_queries'], \sprintf('"direct_queries" option of model "%s"', $entity));
        }

        if (\array_key_exists('max_entries', $options)) {
            $options['max_entries'] = $maxEntries;
        }

        return $options;
    }

    /**
     * The "diff_label_resolvers" option of a model: field => resolver (see DiffLabelResolverLocator::isResolver()), or
     * null. The provider would ignore another value, and a class that is not a resolver, silently.
     *
     * @throws \InvalidArgumentException
     */
    private function validateDiffLabelResolvers(string $entity, mixed $resolvers): void
    {
        if (null === $resolvers) {
            return;
        }

        if (!\is_array($resolvers) || array_any($resolvers, static fn (mixed $resolver, int|string $field): bool => !\is_string($field) || !DiffLabelResolverLocator::isResolver($resolver))) {
            throw new \InvalidArgumentException(\sprintf('The "diff_label_resolvers" option of model "%s" must map field names to resolvers: instantiable classes implementing %s, or interfaces and abstract classes extending it that are bound.', $entity, DiffLabelResolverInterface::class));
        }
    }

    /**
     * The retention policy of these values, or null when they are invalid.
     */
    private static function retentionPolicy(?string $maxAge, ?int $maxEntries): ?RetentionPolicy
    {
        try {
            return new RetentionPolicy($maxAge, $maxEntries);
        } catch (AuditorInvalidArgumentException) {
            return null;
        }
    }

    /**
     * Tells whether the path is valid for #[AuditRoot], which checks it when the change is recorded.
     */
    private function isRootPath(string $path): bool
    {
        try {
            new AuditRoot($path);
        } catch (\InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * @phpstan-assert-if-true array<string> $columns
     */
    private function isColumnList(mixed $columns): bool
    {
        return \is_array($columns) && !array_any($columns, static fn (mixed $column): bool => !\is_string($column));
    }

    /**
     * The global "ignored_columns" option: an array of column names.
     *
     * @return array<string>
     *
     * @throws \InvalidArgumentException
     */
    private function ignoredColumns(mixed $columns): array
    {
        if (!$this->isColumnList($columns)) {
            throw new \InvalidArgumentException('The "auditor.ignored_columns" option must be an array of column names.');
        }

        return $columns;
    }

    /**
     * The "timezone" option, checked here: the audit entries and "audit:clean" read it. Null and an empty string
     * (AUDITOR_TIMEZONE set to nothing) mean UTC, the default.
     *
     * @throws \InvalidArgumentException
     */
    private function timezone(mixed $value): string
    {
        if (null === $value || '' === $value) {
            return 'UTC';
        }

        try {
            if (\is_string($value)) {
                new \DateTimeZone($value);

                return $value;
            }
        } catch (\Exception) {
            // refused below
        }

        throw new \InvalidArgumentException('The "auditor.timezone" option must be a timezone, such as "UTC" or "Europe/Paris".');
    }

    /**
     * The "batch_size" option: "auto", an integer >= 0, or its digits read from the environment. Null and an empty
     * string (AUDITOR_BATCH_SIZE set to nothing) mean "auto", the default: the entries of a transaction are buffered by
     * 500 unless something can read their id (see the Batch INSERT section of the provider configuration).
     *
     * @return 'auto'|int<0, max>
     *
     * @throws \InvalidArgumentException
     */
    private function batchSize(mixed $value): int|string
    {
        if (\is_string($value)) {
            $value = mb_trim($value);
        }

        if (null === $value || '' === $value || (\is_string($value) && EloquentProviderConfiguration::BATCH_SIZE_AUTO === mb_strtolower($value))) {
            return EloquentProviderConfiguration::BATCH_SIZE_AUTO;
        }

        if (\is_int($value) && $value >= 0) {
            return $value;
        }

        // digits, leading zeros allowed (FILTER_VALIDATE_INT refuses "0500"), up to PHP_INT_MAX, which (int) caps them to
        if (\is_string($value) && ctype_digit($value) && (string) (int) $value === (mb_ltrim($value, '0') ?: '0')) {
            return (int) $value;
        }

        throw new \InvalidArgumentException('The "auditor.batch_size" option must be "auto" or an integer greater than or equal to 0.');
    }

    /**
     * What to do with the direct queries, for the provider or for a model: null when it is not set.
     *
     * @throws \InvalidArgumentException
     */
    private static function directQueriesMode(mixed $value, string $option): ?string
    {
        $mode = \is_string($value) ? mb_strtolower(mb_trim($value)) : $value;

        return match (true) {
            null === $mode, '' === $mode => null,
            false === $mode => EloquentProviderConfiguration::DIRECT_QUERIES_IGNORE,
            \in_array($mode, [EloquentProviderConfiguration::DIRECT_QUERIES_IGNORE, EloquentProviderConfiguration::DIRECT_QUERIES_WARN, EloquentProviderConfiguration::DIRECT_QUERIES_AUDIT], true) => $mode,
            default => throw new \InvalidArgumentException(\sprintf('The %s must be "ignore", "warn", "audit" or null.', $option)),
        };
    }

    /**
     * A boolean option read from the environment ("1", "0", "on"…), $default when it is neither.
     */
    private static function bool(mixed $value, bool $default): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    /**
     * A callable option: a callable, or the name of an invokable class resolved from the container.
     *
     * @throws \InvalidArgumentException when the value is neither
     */
    /**
     * Whether a path is absolute: from the root, a Windows drive or share, or a stream wrapper (s3://…).
     */
    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\') || 1 === preg_match('#^([A-Za-z]:[\\\/]|[A-Za-z][A-Za-z0-9+.-]*://)#', $path);
    }

    /**
     * The publishers of "auditor.integrity.anchor": the file of "path", then the "publishers", built by the container
     * when used.
     *
     * @param array{path: null|string, publishers: list<string>} $anchor
     *
     * @return list<CheckpointPublisherInterface|(\Closure(): CheckpointPublisherInterface)>
     */
    private static function checkpointPublishers(array $anchor, Container $container): array
    {
        $publishers = null === $anchor['path'] ? [] : [new NdjsonCheckpointLog($anchor['path'])];
        foreach ($anchor['publishers'] as $class) {
            // built when used: a publisher that cannot be built fails alone
            $publishers[] = static function () use ($container, $class): CheckpointPublisherInterface {
                $publisher = $container->make($class);
                \assert($publisher instanceof CheckpointPublisherInterface);

                return $publisher;
            };
        }

        return $publishers;
    }

    /**
     * The authorities of "auditor.integrity.timestamp.authorities": by URL, an RFC 3161 authority on the PSR-18 client
     * bound in the container (Guzzle otherwise); by class, built by the container.
     *
     * @param list<array{url: null|string, policy: null|string, name: null|string, class: null|string}> $authorities
     *
     * @return list<TimestampAuthorityInterface>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function timestampAuthorities(array $authorities): array
    {
        // checked now, built at their first use (LazyTimestampAuthority): only the seals need them
        $built = [];
        foreach ($authorities as $authority) {
            $class = $authority['class'];
            if (null !== $class) {
                if (!is_a($class, TimestampAuthorityInterface::class, true)) {
                    throw new \InvalidArgumentException(\sprintf('The timestamp authority "%s" of "auditor.integrity.timestamp.authorities" must implement %s.', $class, TimestampAuthorityInterface::class));
                }

                $app = $this->app;
                $built[] = new LazyTimestampAuthority(static function () use ($app, $class): TimestampAuthorityInterface {
                    $instance = $app->make($class);
                    if (!$instance instanceof TimestampAuthorityInterface) {
                        throw new \InvalidArgumentException(\sprintf('The timestamp authority "%s" of "auditor.integrity.timestamp.authorities" must implement %s.', $class, TimestampAuthorityInterface::class));
                    }

                    return $instance;
                }, $class);

                continue;
            }

            $url = $authority['url'];
            \assert(null !== $url);
            $this->assertHttpClient();
            $built[] = new LazyTimestampAuthority(function () use ($url, $authority): TimestampAuthorityInterface {
                [$client, $requestFactory, $streamFactory] = $this->httpClient();

                return new Rfc3161TimestampAuthority($url, $client, $requestFactory, $streamFactory, $authority['policy'], $authority['name']);
            }, $authority['name'] ?? (string) parse_url($url, PHP_URL_HOST));
        }

        return $built;
    }

    /**
     * @throws \LogicException when no PSR-18 client can be built
     */
    private function assertHttpClient(): void
    {
        if ((!$this->app->bound(ClientInterface::class) && !class_exists(GuzzleClient::class)) || (!class_exists(GuzzleHttpFactory::class) && !class_exists(Psr17Factory::class))) {
            throw new \LogicException('The timestamp authorities given by URL need a PSR-18 client: run "composer require guzzlehttp/guzzle".');
        }
    }

    /**
     * @return array{ClientInterface, RequestFactoryInterface, StreamFactoryInterface}
     *
     * @throws \LogicException
     */
    private function httpClient(): array
    {
        $client = match (true) {
            $this->app->bound(ClientInterface::class) => $this->app->make(ClientInterface::class),
            // with timeouts: an authority that never answers must fail the seal, not hold it (and its isolation lock)
            class_exists(GuzzleClient::class) => new GuzzleClient(['connect_timeout' => self::TIMESTAMP_CONNECT_TIMEOUT, 'timeout' => self::TIMESTAMP_TIMEOUT]),
            default => null,
        };
        $factory = match (true) {
            class_exists(GuzzleHttpFactory::class) => new GuzzleHttpFactory(),
            class_exists(Psr17Factory::class) => new Psr17Factory(),
            default => null,
        };
        if (!$client instanceof ClientInterface || null === $factory) {
            throw new \LogicException('The timestamp authorities given by URL need a PSR-18 client: run "composer require guzzlehttp/guzzle".');
        }

        return [$client, $factory, $factory];
    }

    private function resolveCallable(mixed $value, string $option): ?callable
    {
        if (null === $value) {
            return null;
        }

        if (\is_string($value) && class_exists($value)) {
            $value = $this->app->make($value);
        }

        if (!\is_callable($value)) {
            throw new \InvalidArgumentException(\sprintf('The "auditor.%s" option must be a callable or the name of an invokable class, %s given.', $option, get_debug_type($value)));
        }

        return $value;
    }
}
