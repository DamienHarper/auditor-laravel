# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project overview

`auditor-laravel` is a Laravel integration package for [`damienharper/auditor`](https://github.com/DamienHarper/auditor). It wires the auditor core + `damienharper/auditor-eloquent-provider` into a Laravel application via a Service Provider, exactly as `auditor-bundle` does for Symfony.

Active development targets **1.x** on `main` (PHP ≥ 8.4, Laravel 13, auditor 5, PHPUnit 12.5 or 13). This package and its Eloquent provider require Symfony ^8.1 components, which only Laravel 13 accepts.

`docs/` is published to the documentation site (auditor-docs, section `auditor-laravel`), which reads it from the highest tag of each major: `.github/workflows/docs-release.yml` asks auditor-docs to publish on each `X.Y.Z` tag, and `docs-check.yml` builds the site with the `docs/` of a pull request. `skills/auditor-laravel/SKILL.md` (Agent Skill, shipped in the package: `skills/` is not export-ignored) and `context7.json` describe the package for AI agents: keep the skill in step with the configuration, the commands and the viewer.

## Commands

```bash
composer test              # PHPUnit, SQLite in-memory via testbench
composer test:coverage     # with Xdebug coverage
composer testdox           # testdox format
composer qa                # rector + cs-fix + phpstan
composer docs:reference    # rewrite the generated blocks of docs/ (quick reference of config/auditor.php)
composer cs-fix            # fix style
composer cs-check          # dry-run style check
composer phpstan           # static analysis (level max)
```

### Agent commands (token-efficient, silent output)
When running as an AI agent, use these variants instead — they suppress progress bars and
verbose output while still surfacing errors:
```bash
composer agent-cs-fix      # php-cs-fixer --quiet
composer agent-phpstan     # phpstan --no-progress
composer agent-rector      # rector --no-progress-bar
composer agent-test        # phpunit --no-progress
composer agent-qa          # agent-rector + agent-cs-fix + agent-phpstan
```

### Docker matrix (Makefile)
```bash
make tests php=8.5                      # PHPUnit in Docker (PHP 8.4–8.6, Laravel 13); no db option
make tests args='--filter=AuditingTest'
make qa                                 # rector + cs-fix + phpstan in Docker
make build-assets                       # rebuild resources/dist/app.css and preflight.css (Tailwind standalone CLI)
make help                               # all targets and options
```

### Git worktrees (Makefile)
Parallel work happens in worktrees under `.claude/worktrees/<name>/` (git-ignored), each with its
own `vendor/` and `tools/`. The `wt-*` targets run the `composer agent-*` scripts with the host
PHP; `wt=<name>` can be omitted when `make` runs from inside the worktree.
```bash
make wt-create branch=feature/my-feature   # new branch from the freshly fetched origin/HEAD, then install
make wt-qa wt=feature-my-feature           # composer agent-qa
make wt-test wt=feature-my-feature args='--filter=AuditingTest'
make wt-clean wt=feature-my-feature confirm=yes   # refused while the worktree has uncommitted changes
```
Other targets: `wt-init`, `wt-list`, `wt-exec args=<cmd>`, `wt-phpstan`. The Docker targets also
work from a worktree (`make -C .claude/worktrees/<name> tests`): each checkout has its own Compose project, so its
own vendor volumes. They delete `composer.lock` and reinstall as root in the container: run `composer install` again
on the host afterwards. Xdebug is off unless `XDEBUG_MODE` is set.

### GitHub Actions
In `.github/workflows/`, every action is pinned to a full commit SHA with its version in a comment (`@<sha> # v7.0.1`),
updated by Dependabot after a cooldown of 7 days (security fixes too: GitHub raises no alert for a SHA, update the pin by
hand when one is announced): never a tag nor a branch. The reusable workflow of auditor-docs is pinned the same way and
updated by hand.

## Architecture

### Entry point
`AuditorServiceProvider` (`src/AuditorServiceProvider.php`) is the main entry point. It:
- In `register()`: binds `Auditor`, `EloquentProvider`, `Reader` to the service container
- In `boot()`: publishes config/views, loads routes conditionally (`loadRoutes()`; auditor-filament holds them back with `deferRoutes()` until the panels are known), registers Artisan commands, the `optimize` commands and the schema update after `migrate`

### Two event dispatchers (critical)
- `symfony/event-dispatcher` → used by `Auditor` core to route `LifecycleEvent` to storage providers
- `illuminate/events` → used by `EloquentSubscriber` to capture Eloquent model events

These are **two distinct instances**. The Symfony dispatcher is instantiated fresh in the container. Do NOT confuse them. A listener of the Symfony dispatcher hands each `LifecycleEvent` to Laravel's (read from the current container, so `Event::fake()` applies) before it is persisted: applications use `Event::listen(LifecycleEvent::class, …)`.

### Long-running processes
Services built at boot read the request, the auth and the events through the current container (`Container::getInstance()`, facades): under Octane each request has its own. The Octane `RequestReceived` / `TaskReceived` / `TickReceived` events (listened by name, Octane is not a dependency) reset the provider and the blame context stack; a queued job (not `SyncJob`) resets the provider. The `#[DiffLabel]` resolvers are built by the current container at each use (bindings decide on sharing).

### Key classes

| Class | Path | Purpose |
|---|---|---|
| `AuditorServiceProvider` | `src/AuditorServiceProvider.php` | Laravel service provider — main wiring |
| `Auditor` (facade) | `src/Facades/Auditor.php` | The `Reader` (`createQuery`, `createRootQuery`, `find`, `getReadableEntities`, `getLastChanges`…) |
| `UserProvider` | `src/User/UserProvider.php` | `Auth::user()` → `AuditorUserInterface` (id, email or id, class), impersonator from `impersonator_resolver` |
| `RoleChecker` | `src/Security/RoleChecker.php` | Gate abilities of `Auth::user()` (not the blame user provider) → `RoleCheckerInterface`; refuses without user when roles are set (as the bundle), console included |
| `SecurityProvider` | `src/Security/SecurityProvider.php` | `[Request::ip(), default guard if it has a user]` of an HTTP request (app not running in the console, or a request with a route: tests), `[null, null]` otherwise |
| `IpAnonymizingSecurityProvider` | `src/Security/IpAnonymizingSecurityProvider.php` | Wraps the security provider with `anonymize_ip` |
| `ConsoleBlame` | `src/Blame/ConsoleBlame.php` | `CommandStarting` / `CommandFinished`: command name as user, `console` blame context (as the bundle); not for `Artisan::call()` from HTTP or a job |
| `QueueBlame` | `src/Blame/QueueBlame.php` | Dispatcher in the hidden Context of a job (`blame_job_dispatcher`), `queue` blame context and dispatcher as user provider in the worker (not for `SyncJob`); `BlameContextStack::popTo()` drops the contexts a command or job leaves |
| `AgentBlame` | `src/Blame/AgentBlame.php` | Laravel AI (optional, listened by event name): an `agent` blame context (`BlameContext::agent()`) from `InvokingTool` to `ToolInvoked` / `ToolFailed`, the ones left over ended with their agent (`AgentPrompted`, `AgentStreamed`, `AgentFailed`); none for a sub-agent called as a tool (`AgentTool`), whose stream hands control back to the application before it ends; run = invocation of the outermost agent, followed from `PromptingAgent` / `StreamingAgent` |
| `ExtraDataProvider` | `src/ExtraData/ExtraDataProvider.php` | Opt-in `extra_data`: route name |
| `DiffLabelResolverLocator` | `src/Label/DiffLabelResolverLocator.php` | PSR-11 locator of the `#[DiffLabel]` resolvers given to the provider: any instantiable `DiffLabelResolverInterface` class, or a bound interface / abstract class extending it, built by the current container at each use (the `has()` of the Laravel container only knows bound services) |
| `ChannelLogger` | `src/Logging/ChannelLogger.php` | Logger of the provider (warnings of `direct_queries`) |
| `UpdateSchemaCommand` | `src/Console/UpdateSchemaCommand.php` | `audit:schema:update` Artisan command |
| `CleanAuditLogsCommand` | `src/Console/CleanAuditLogsCommand.php` | `audit:clean` (`Isolatable`, `ConfirmableTrait`): the provider's `RetentionPruner`, as the Doctrine provider's command (`keep` ISO duration, `--date`, `--include` / `--exclude`, model policies `max_age` / `max_entries`); `--policies` applies the policies only, plus `retention.default_max_age` (the scheduled run); cleans per audit table (models sharing one share its policy, different policies refused) and deletes the orphan `audit_root` rows itself once no model has roots (the pruner only does it while one has) |
| `RebuildRootsCommand` | `src/Console/RebuildRootsCommand.php` | `audit:roots:rebuild`: the provider's `RootIndexRebuilder` (`Isolatable`) |
| `VerifyAuditLogsCommand`, `CreateCheckpointCommand`, `GenerateIntegrityKeyCommand`, `AdoptAuditLogsCommand` | `src/Console/` | `audit:verify` (`--anchor`, `--dispatch-events`: a `ChainVerifiedEvent` per table on Laravel's events, with the stored verification record; a verification record per table unless `--no-record`, a record that cannot be stored fails the command; scheduled by `integrity.verify.schedule`, `--no-record` with `verify.record` false), `audit:checkpoint` (`Isolatable`, scheduled by `integrity.checkpoint.schedule`, then timestamps the checkpoints), `audit:integrity:keygen`, `audit:integrity:adopt` (`Isolatable`): the provider's `IntegrityManager`, as the Doctrine provider's commands |
| `CheckpointPublishers` | `src/Integrity/` | `integrity.anchor`: each committed checkpoint copied to `anchor.path` (`NdjsonCheckpointLog`) and the `anchor.publishers` (built by the current container), a listener of the Symfony dispatcher (a failure is a `CheckpointDispatchException`) |
| `RevertCommand` | `src/Console/RevertCommand.php` | `audit:revert`: the provider's `Reverter` (transaction ids or `--agent-run`, `--conflict`, `--dry-run`, `--force`), as the Doctrine command; checks no ability |
| `RevertController`, `ActionReverts` | `src/Http/Controllers/`, `src/Viewer/` | `/audit/transaction/{hash}/revert` (route `auditor.revert`, only with `viewer.revert_ability`, a Gate ability), as the bundle's: plan, then POST with the CSRF token of the session (checked in the controller too, as the middleware are an option) and the fingerprint of the plan (409 and the new plan when it changed); 403 unless the reader sees every entry of the action (`isRevertible()`, the `Reverter` ignores roles and `read_scope`); obstacles told by `ObstacleKind` (`viewer.audit.revert.obstacle.*`, a new case needs a text in the 9 locales: `LanguageFilesTest`), without the objects of the models the user may not view; values shown as `***` when the `read_scope` hides a part of the history of the object (`hidesHistory()`) |
| `SnapshotCommand` | `src/Console/SnapshotCommand.php` | `audit:snapshot` (`Isolatable`): the provider's `Snapshotter`, as the Doctrine command (models or `--all`, `--batch-size`, `--force`, `--dry-run`); models of the same table and audit table snapshotted once, models of different tables sharing an audit table refused without `--force` |
| `ExportAuditLogsCommand` | `src/Console/ExportAuditLogsCommand.php` | `audit:export`: the provider's `AuditExporter` (roles and `read_scope` apply), options of the Doctrine command; dates read in the auditor timezone, `--output` file opened at the first write and deleted on any failure, errors and the models left out by the roles on the error output, data written at any verbosity |
| `DoctorCommand` | `src/Console/DoctorCommand.php` | `audit:doctor`: the provider's `Doctor`, given every model of the `discover` directories and the `#[Auditable]` ones of `app/`, plus its own "Model discovery" check (missing directories, classes not loaded, stale `auditor.php` and configuration caches); exit 1 on an error or when the given model is not audited |
| `AuditorCollectorProvider`, `AuditorCollector`, `WriteRecorder` | `src/Debugbar/` | "Auditor" tab of Laravel Debugbar 4 (optional), added to `debugbar.custom_collectors` in `register()`: each write query is attributed through the call stack to a model, a `BelongsToMany` or no model, then matched with the `LifecycleEvent`s (`Outcome`: `audited`, `ignored`, `warning`); the reasons come from `EloquentProvider::getNotAuditedReason()`. The outcome of a direct query comes from its `DirectQueryEvent`, matched by connection and SQL whichever comes first of the event and the `QueryExecuted`; its entries (`"direct": true`) are not listed one by one. A new limit goes to `docs/troubleshooting.md` |
| `InstallCommand` | `src/Console/InstallCommand.php` | `auditor:install`: publishes the config |
| `CacheModelsCommand`, `ClearModelsCommand` | `src/Console/` | `auditor:cache`, `auditor:clear` (discovered models) |
| `ModelDiscovery` | `src/Discovery/ModelDiscovery.php` | Finds the `#[Auditable]` models in directories |
| `UpdateSchemaAfterMigrations` | `src/Schema/UpdateSchemaAfterMigrations.php` | Audit tables updated after `migrate` |
| `HasAuditHistory` | `src/Concerns/HasAuditHistory.php` | Model trait: `auditHistory()` (the provider's `RootQuery`), `lastAuditChange(s)()`, through the `Reader` (roles and `read_scope` apply) |
| `InteractsWithAudits` | `src/Testing/InteractsWithAudits.php` | Test trait, as the bundle's `AuditAssertionsTrait`: `getAuditEntries()`, `assertAuditCount()`, `assertAuditFieldChanged()` (model, or class and key), read without roles nor `read_scope`, field changes from insert / update entries only (no snapshot); under `RefreshDatabase` / `DatabaseTransactions` the provider writes the entries in the test transaction |
| `ViewerController` | `src/Http/Controllers/ViewerController.php` | Viewer pages, as the bundle's `ViewerController` (overview, model stream / object history, transaction, user, revisions, compare); older actions as a fragment (`X-DH-Auditor-Fragment` header), the model stream by cursor (`ActionCursor`, `?after=`, its count and filter options cached by `ActivityGraphProvider`, filtered counts only for known values, not under a `read_scope`), the details of an action as a fragment (`?details=`, loaded by `viewer.js` when opened, 4 requests at a time) |
| `AuthorizeViewer` | `src/Http/Middleware/AuthorizeViewer.php` | Checks the `viewAudit` gate on every viewer route, only when the application defines it |
| `ExportController` | `src/Http/Controllers/ExportController.php` | `/audit/export` (route `auditor.export`, before the model routes), as the bundle's: the provider's `AuditExporter` streamed with `streamDownload()`; format, dates (auditor timezone), role (403, checked before the model: 404) and the queries (`read_scope`: 403 for a named model) checked before the stream starts |
| `EnsureAuditorIsEnabled` | `src/Http/Middleware/EnsureAuditorIsEnabled.php` | 404 on the viewer and the export while auditor is disabled (as the bundle's `ViewerEventSubscriber`) |
| `LogViewerAccess` | `src/Http/Middleware/LogViewerAccess.php` | Opt-in access log (`viewer.access_log`, channel of `config/logging.php`), as the bundle's `ViewerAccessListener`: first middleware of the viewer routes (refusals of the other middleware logged with their status, exceptions rendered by the router), one `info` line after the response (route name in the message, not a placeholder); known query parameters only (plus `conflict` from the form of a revert), closed-set values only; user and impersonator from the auditor user provider, IP from the security provider |
| `History` (`<x-auditor::history>`) | `src/View/Components/History.php` | History of a model in the pages of the app, as the bundle's `<twig:DhAuditor:History>` (`componentNamespace` `auditor`): `RootQuery` page, `HistoryElementInterface` elements mixed by sort key (`element-view`, `Htmlable` or text), `title` / `empty` slots, cursor in the query string (`auditor_after`), relative to the page of the reader during a Livewire request (header `X-Livewire`, parameters of the Referer, cursor of the `after` attribute only) |
| `HistoryPhraser`, `ValueFormatter`, `Part\*` | `src/History/` | Ported from the bundle (Damien's choice: no extraction to core): an action told as a `Phrase` of `Fragment`s; values read through the casts of the model |
| `ChangeDescriberLocator` | `src/History/ChangeDescriberLocator.php` | PSR-11 locator of the `change_describers` option (`#[AsChangeDescriber]`, keys `FQCN::field` / `FQCN`), built by the current container at each use |
| `HistoryTranslator` | `src/Translation/HistoryTranslator.php` | Symfony `Translator` (ICU) fed with the `auditor::history` / `auditor::fields` language files of Laravel, following its locale and fallback |
| `ViewerHelpers` | `src/View/ViewerHelpers.php` | `$auditor` of the package views (view composer on `auditor::*`): the counterpart of the bundle's Twig functions |
| `IntegrityStatuses` | `src/Viewer/IntegrityStatuses.php` | Integrity of the chained tables for the viewer, as the bundle's (`viewer.integrity`, on by default, an unreadable value throws, disabled instance when off; a model may be chained with `integrity.enabled` off): the provider `Reader`'s `IntegrityStatusReaderInterface`, nothing verified at page load; tables of the overview, panel of the model stream (`audit/partials/integrity/`, section `dh_auditor_integrity`), `sealed` of each row (`history/partials/sealed.blade.php`), "late" after 2 runs of `integrity.verify.schedule` in `app.schedule_timezone` gone by without record (the run in progress not counted) (never with `verify.record` false); a `QueryException` (verification table not created yet) shows nothing; dates shown in the auditor timezone (`ViewerHelpers::inAuditorTimezone()`) |
| `Overview`, `ObjectHistory`, `ActivityGraphProvider`, `ObjectExistence`, `AuditViewerUrlGenerator`… | `src/Viewer/` | Data of the viewer pages, as the bundle's `src/Viewer/`; the cache of the viewer (`viewer.cache`, the keys left out read from the former `activity_graph.cache`; held by `ActivityGraphProvider`, there with the graph disabled too) is a Laravel cache store (tag `dh_auditor.activity` when the store has tags) |
| `DatabaseIdentifier` | `src/Viewer/DatabaseIdentifier.php` | Part of the keys of that cache, as the bundle's: the database the entries of a model are read from (options of the connection, and the current database asked on each call), for an application that switches databases (one per tenant). A value computed from audit entries is cached through `ActivityGraphProvider::rememberPerDatabase()`, never `remember()` alone |
| `ClearActivityCacheCommand` | `src/Console/ClearActivityCacheCommand.php` | `audit:cache:clear` (`--entity`) |
| `McpServerCommand` | `src/Console/McpServerCommand.php` | `audit:mcp`, as the bundle's: the MCP server of `damienharper/auditor-mcp` over stdio, reading as `--user` (email, or id; found by the user provider of `--guard`, set on that guard, made the default one for `Auth::user()`; a `QueryException` of the lookup is "not found"), forgotten at the end and the default guard put back; human messages on the error output |
| `McpController`, `PhraserHistoryDescriber` | `src/Http/Controllers/`, `src/Mcp/` | `/{viewer prefix}/mcp` (route `auditor.mcp`, `routes/mcp.php`, loaded before the viewer routes, whose `/{entity}` would take it; own switch `mcp.http`, independent of the viewer): sessionless Streamable HTTP after `mcp.http.middleware`; the client authenticated by the `mcp.http.guard` guard in the controller (not an `auth` middleware, which answers without `WWW-Authenticate` or redirects), that guard made the default one; 401 + `WWW-Authenticate: Bearer` without user, 403 (no `WWW-Authenticate`) without `required_ability` (`viewAudit` when null and defined); phrases of the MCP results through `HistoryPhraser` |

### Config file
`config/auditor.php` is published to the application's `config/` directory. All options have sensible defaults.
`full_snapshot_on_remove`, `skip_disabled_entities`, `compression` (env strings normalized to bool), `batch_size` (`'auto'`, the default, any case; int ≥ 0, digit strings accepted, leading zeros included; empty = `'auto'`; anything else throws), `ignored_columns_resolver`, `entity_label_resolver`, `root_resolver` and `read_scope` (applied by the provider's `Reader` to every query: viewer, facade, `audit:export`; not the other commands) are passed to the provider; the global `ignored_columns` and the `ignored_columns` / `audited_columns` options of a model in `entities` must be arrays of names, `roots` an array of valid `#[AuditRoot]` paths, `diff_label_resolvers` must map fields to `DiffLabelResolverInterface` classes (checked at build). With `skip_disabled_entities`, code that walks `getEntities()` filters it with `EloquentProvider::hasAuditTable()` (commands, viewer).
`user_provider`, `impersonator_resolver`, `security_provider`, `role_checker`, `extra_data_provider`, `ignored_columns_resolver`, `entity_label_resolver`, `root_resolver` and `read_scope` take a callable or the name of an invokable class, resolved from the container (`resolveCallable()`) once, when the configuration is loaded (under Octane, such a class reads request-bound services at call time, as the built-in providers do); anything else throws at boot. `retention.schedule` (cron, checked at boot) schedules `audit:clean --policies --force --isolated` (`callAfterResolving(Schedule::class)`), `retention.default_max_age` is read by that run (`AuditorServiceProvider::retentionOptions()`); the `max_age` / `max_entries` options of a model are checked and normalized at build (digit strings, empty = null). `mask_secret` (`AUDITOR_MASK_SECRET`, empty = none) is passed to the provider for `#[Mask(strategy: MaskStrategy::KeyedHash)]`. `integrity` (`AuditorServiceProvider::integrityOptions()`, checked at boot: a boolean is `enabled` alone, env strings normalized, `verify_keys` a list or a comma-separated string, `checkpoint.schedule` a cron that needs `signing_key`, `timestamp` (`authorities`: URLs, comma-separated in the env, `{url, policy, name}` or `{class}`; certificates), `anchor` (`path`, `publishers` classes), `verify` (`schedule`, `from_last_seal`, `record`)) is passed to the provider as `integrity`, `integrity_signing_key`, `integrity_verify_keys`, `integrity_timestamp_*` (an authority by URL is an `Rfc3161TimestampAuthority` on the bound PSR-18 `ClientInterface`, Guzzle otherwise); the schedules run `audit:checkpoint --isolated` and `audit:verify --dispatch-events` (`--from-last-seal`, `--anchor`, `--no-record` with `verify.record` false); the model option `integrity` must be a boolean or null. `CheckpointCreatedEvent` and `DirectQueryEvent` are forwarded to Laravel's dispatcher, as `LifecycleEvent`. `direct_queries`, `direct_queries_max_rows`, `direct_queries_unsupported` and `direct_queries_log_channel` (`AuditorServiceProvider::directQueriesOptions()`, any case, empty = default, `false` = `ignore`, anything else throws at boot; the model option `direct_queries` likewise) are passed to the provider, with a `ChannelLogger` (channel resolved at each message, for Octane; placeholders replaced there, as a channel may not do it). The entries of direct queries (`Entry::isDirect()`) carry the `SQL` badge (`history/partials/direct.blade.php`, in `origin` and on the compare page) and `Phrase::$note` (`note.direct` of `lang/*/history.php`), said after the text of the phrase only. `mcp` (the bundle's `dh_auditor.mcp` option for option, plus `log_channel`, `http.middleware` and `http.guard`; `integrity_status` hides `get_integrity_status`; `http.required_ability` for the bundle's `required_role`) is read by `AuditorServiceProvider::mcpOptions()` and checked at boot, even when off: limits as integers (digit strings accepted), switches as booleans (an unreadable privacy switch throws), lists as lists; an enabled server without `damienharper/auditor-mcp` (or an endpoint without the PSR-7 bridge and `nyholm/psr7`) throws at boot. The MCP services are bound only when `AuditTools` exists, the command only registered when `mcp.enabled`.


The quick reference of `docs/configuration/index.md` (between `<!-- reference:config -->` and `<!-- /reference -->`) is `config/auditor.php` without its comments, generated by `tests/Docs/`: run `composer docs:reference` after changing the file. `DocsReferenceTest` fails while it is not up to date, and when an option (or a `viewer.*` option) has no `##`/`###` section in that page.

### Model discovery and audit tables
The provider only audits the models in `entities`: `auditedEntities()` adds the models marked `#[Auditable]` found by `ModelDiscovery` (files containing `Auditable` only, classes read from tokens then autoloaded, a file that fails to load skipped) in the `discover` directories (`app/Models` by default), or read from `bootstrap/cache/auditor.php` (`auditor:cache` / `auditor:clear`, registered with `optimizes()`). `UpdateSchemaAfterMigrations` updates the audit tables after `migrate` (`MigrationsEnded` / `NoPendingMigrations`, method `up`), not with `--pretend` (read from `CommandStarting`, as `NoPendingMigrations` has no options) nor when the migrated connection is not an auditing one, unless `update_schema_on_migrate` is false. Command events are only dispatched in tests that use `WithConsoleEvents`; `TestCase::setUp()` deletes a leftover `bootstrap/cache/auditor.php` of the Testbench skeleton. Tests set `auditor.discover` and `auditor.entities` in `getEnvironmentSetUp()`; a test that rebuilds `EloquentProviderConfiguration` must give it a provider (`new EloquentProvider($configuration)`) for the attributes to be read.

Testbench applies `#[DefineEnvironment]` before `getEnvironmentSetUp()`: a key set by both keeps the value of `getEnvironmentSetUp()`, so a test that varies an option at boot sets it only through `#[DefineEnvironment]`. A test that only checks how an option is read (often with `#[TestWith]` values) may set it after boot and rebuild the singleton that reads it (`config()->set()`, then `forgetInstance(EloquentProviderConfiguration::class)`), as long as `getEnvironmentSetUp()` does not set that key. Defaults of a test class go in a class-level `#[DefineEnvironment]`, applied before the method-level ones (see `RootsTest`).

### Viewer
Blade port of the bundle viewer: views in `resources/views/` (`audit/` pages, `history/` rows and phrases), every
Tailwind class `dh:`-prefixed (`ViewerControllerTest::testEveryClassOfTheViewsCarriesThePrefix`), no inline script nor
style. `viewer.domain` limits the routes (MCP endpoint included) to a domain, and makes the URLs of `AuditViewerUrlGenerator`
absolute. The pages extend `$auditor->layout()` (`viewer.layout`, the layout of the package by default). CSS sources in `resources/css/` (copied from the bundle), compiled files **committed** in `resources/dist/`
(`app.css`, `preflight.css`, plus `viewer.js`), published to `public/vendor/auditor` (tags `auditor-assets` and
`laravel-assets`; `auditor:install` publishes them with `--force`). After a view or CSS change that uses new classes,
run `make build-assets` (Tailwind standalone CLI, pinned like the bundle) and commit `resources/dist/`. Page texts in
`lang/{locale}/viewer.php` (Laravel syntax, 9 locales, same keys in every locale: `LanguageFilesTest`), phrases in
`lang/{locale}/history.php` (ICU). Eloquent has no text nor time cast: a long text is told by its length, a time is
shown as stored, a model without label is named `#id`. The `queue` blame context is the `system` origin.

Blade traps: never mix inline `@php(...)` with `@php … @endphp` blocks in one file (the views use blocks only); a
directive glued to a word character (`@endif@endforeach`) is not parsed; `@include` passes the parent's variables, so
partials get theirs explicitly; compiled views are cached under `vendor/orchestra/testbench-core/laravel/storage/framework/views/`.

### Pivot M2M caveat
Many-to-many auditing requires `->using(CustomPivot::class)` on the Eloquent relation. Standard `attach()`/`detach()` bypass Eloquent events and are not audited.

## Testing conventions

Tests use [orchestra/testbench](https://github.com/orchestral/testbench) to boot a minimal Laravel application.

```php
// Base test case pattern
class MyTest extends \Orchestra\Testbench\TestCase
{
    protected function getPackageProviders($app): array
    {
        return [AuditorServiceProvider::class];
    }
}
```

Test fixtures (Eloquent models used only in tests) live in `tests/Fixtures/`.
