---
name: auditor-laravel
description: Use when adding audit logs or a model change history to a Laravel application with damienharper/auditor-laravel 1.x, on top of auditor 5.x (>= 5.4) and auditor-eloquent-provider 1.x (>= 1.4). Covers install, config/auditor.php, model attributes, the audit viewer and its access control (viewAudit gate, roles), custom user, security and role providers, extra data, blame contexts, Artisan commands, histories in your pages, the read-only MCP server for AI assistants and asserting audit entries in application tests.
---

# auditor-laravel (Laravel audit logs, 1.x)

`damienharper/auditor-laravel` (namespace `DH\AuditorLaravel`) records every insert, update, removal and many-to-many
(dis)association of audited Eloquent models into audit tables (`<table>_audit` by default), and shows them in a web
viewer. It is the Laravel counterpart of auditor-bundle for Symfony: same audit format, same viewer.

The work is split over three packages; auditor-laravel requires the other two:

| Package | Role |
|---|---|
| `damienharper/auditor` (5.x, >= 5.4) | Core: `Auditor`, `Configuration`, attributes (`DH\Auditor\Attribute\*`), `Entry` model, blame, events |
| `damienharper/auditor-eloquent-provider` (1.x, >= 1.4) | `EloquentProvider`: change detection, audit tables, `Reader`, retention, snapshot and export services |
| `damienharper/auditor-laravel` (1.x) | Laravel wiring (`config/auditor.php`), user/security/role providers from Auth and Gate, viewer at `/audit`, export, Artisan commands, console, queue and AI agent blame, scheduled retention, Blade component, test assertions |

Full documentation: https://damienharper.github.io/auditor-docs/auditor-laravel

## 1. Check the versions first

Run `composer show damienharper/auditor-laravel` (or read `composer.lock`). This skill describes **1.x**.

| auditor-laravel | auditor | auditor-eloquent-provider | PHP | Laravel |
|---|---|---|---|---|
| 1.x | >= 5.4 | 1.x (>= 1.4) | >= 8.4, `ext-intl` | 13 |

auditor-laravel requires Symfony ^8.1 components, which only Laravel 13 accepts: Laravel 12 and older cannot install it.

## 2. Install

```bash
composer require damienharper/auditor-laravel
php artisan auditor:install      # publishes config/auditor.php and the viewer assets (public/vendor/auditor/)
```

- The service provider `DH\AuditorLaravel\AuditorServiceProvider` and the `Auditor` facade are auto-discovered.
- Models under `app/Models` that declare `#[Auditable]` are discovered (`discover` option); `php artisan optimize`
  caches that list (`auditor:cache`): rebuild it after adding or removing `#[Auditable]` in production.
- `php artisan migrate` creates or updates the audit tables after the migrations (also when none was pending), unless
  `update_schema_on_migrate` is `false`; `php artisan audit:schema:update` does it on demand. Run it yourself for
  migrations on another connection than the audited one (`--database=tenant`).

## 3. Configure `config/auditor.php`

Main options (defaults shown). Only change what you need.

```php
return [
    'enabled' => env('AUDITOR_ENABLED', true),
    'timezone' => env('AUDITOR_TIMEZONE', 'UTC'),             // timezone of created_at
    'connection' => env('DB_CONNECTION', 'mysql'),            // audited connection
    'storage_connection' => env('AUDITOR_STORAGE_CONNECTION'), // null: same as 'connection'
    'storage_mapper' => null,                                 // callable(string $entity, array $storageServices): StorageService
    'table_prefix' => '', 'table_suffix' => '_audit',
    'mask_secret' => env('AUDITOR_MASK_SECRET'),              // key of #[Mask(strategy: MaskStrategy::KeyedHash)]
    'ignored_columns' => [],                                  // attribute names ignored on every model
    'ignored_columns_resolver' => null,                       // callable(Model): list<string>
    'entity_label_resolver' => null,                          // callable(Model): ?string
    'root_resolver' => null,                                  // callable(Model): array<string, ?Model>
    'read_scope' => null,                                     // callable(Query $query, string $entity): void (e.g. tenant)
    'full_snapshot_on_remove' => false,                       // remove entries keep every audited column as "old"
    'skip_disabled_entities' => false,                        // no audit table for models disabled by configuration
    'batch_size' => 'auto',                                   // multi-row INSERTs by 500 unless something can read the "id"; 0: one INSERT each
    'direct_queries' => 'ignore',                             // UPDATE/DELETE without model event (query builder, SQL, saveQuietly()): 'warn' logs, 'audit' audits ("direct": true, SQL badge)
    'direct_queries_max_rows' => 1000,                        // with 'audit': more rows changed = cannot be audited
    'direct_queries_unsupported' => 'throw',                  // with 'audit': 'throw' (UnauditableQueryException) or 'log' (runs unaudited)
    'direct_queries_log_channel' => null,                     // channel of config/logging.php for the warnings
    'compression' => false,                                   // MariaDB only: JSON COMPRESSED diffs/extra_data
    'entities' => [
        App\Models\User::class => [
            'enabled' => true,
            'ignored_columns' => ['password', 'remember_token'],
            'audited_columns' => null,                        // allowlist; ignoring always wins
            'roles' => ['view' => ['admin', 'auditor']],      // Gate abilities, any of them
            'diff_label_resolvers' => ['team_id' => TeamLabel::class],
            'roots' => ['company'],                           // also in the history of its company
            'max_age' => 'P2Y', 'max_entries' => null,        // retention policy (audit:clean)
            'integrity' => null,                              // true/false: chain this model whatever integrity.enabled
            'direct_queries' => null,                         // 'ignore', 'warn', 'audit' for this model; also #[Auditable(directQueries:)]
        ],
    ],
    'retention' => ['schedule' => null, 'default_max_age' => null], // cron: schedules audit:clean --policies
    'integrity' => [                                          // hash chain + Ed25519 checkpoints (off by default)
        'enabled' => env('AUDITOR_INTEGRITY', false),
        'signing_key' => env('AUDITOR_INTEGRITY_SIGNING_KEY'), // php artisan audit:integrity:keygen
        'verify_keys' => env('AUDITOR_INTEGRITY_VERIFY_KEYS', []), // public keys of former signing keys
        'checkpoint' => ['schedule' => env('AUDITOR_INTEGRITY_SCHEDULE')], // cron: schedules audit:checkpoint
        'timestamp' => ['authorities' => env('AUDITOR_INTEGRITY_TIMESTAMP_AUTHORITIES', []), 'trusted_certificates' => env('AUDITOR_INTEGRITY_TIMESTAMP_CERTIFICATES', [])], // RFC 3161, PEM paths relative to base_path()
        'anchor' => ['path' => env('AUDITOR_INTEGRITY_ANCHOR'), 'publishers' => []],     // copy of the checkpoints
        'verify' => ['schedule' => env('AUDITOR_INTEGRITY_VERIFY_SCHEDULE'), 'from_last_seal' => false, 'record' => true], // scheduled audit:verify; record: store a verification record
    ],
    'discover' => [app_path('Models')],
    'update_schema_on_migrate' => true,
    'user_provider' => null, 'impersonator_resolver' => null, 'security_provider' => null,
    'anonymize_ip' => false,                                  // store 192.168.1.0 for 192.168.1.42
    'role_checker' => null, 'extra_data_provider' => null,
    'blame_job_dispatcher' => true,                           // queued jobs blame the user who dispatched them
    'viewer' => [
        'enabled' => env('AUDITOR_VIEWER_ENABLED', false),
        'page_size' => 50,                                    // actions per page (also <x-auditor::history>)
        'middleware' => ['web', 'auth'],
        'prefix' => 'audit',
        'domain' => null,                                     // domain of its routes (null: any)
        'layout' => null,                                     // view the pages extend (yields dh_auditor_content)
        'cache' => ['enabled' => true, 'store' => null, 'ttl' => 300], // action counts, filter lists, graph
        'activity_graph' => ['enabled' => true, 'days' => 30, 'layout' => 'bottom'],
        'access_log' => ['enabled' => false, 'channel' => null], // one log line per viewer / export request
        'integrity' => true,                                  // state of the chained tables, "Sealed" actions
        'revert_ability' => null,                             // Gate ability that may revert an action from its page (null: off)
    ],
    'change_describers' => [],                                // #[AsChangeDescriber] classes
];
```

- The callable options take a callable or the **name of an invokable class**, resolved from the container once, when
  the configuration is loaded. Prefer class names: a closure breaks `php artisan config:cache`. Under Octane, read
  `request()` / `Auth::user()` when called, not in the constructor.
- Invalid values (columns not a list of names, bad `roots` path, bad cron, bad timezone, a `diff_label_resolvers`
  class that does not implement `DH\Auditor\Contract\DiffLabelResolverInterface`) throw at boot.

Reference: https://damienharper.github.io/auditor-docs/auditor-laravel/configuration ·
multi-database storage: https://damienharper.github.io/auditor-docs/auditor-laravel/configuration/storage

## 4. Mark models with attributes (alternative or complement to the config)

```php
use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\AuditRoot;
use DH\Auditor\Attribute\DiffLabel;
use DH\Auditor\Attribute\Ignore;
use DH\Auditor\Attribute\Mask;
use DH\Auditor\Attribute\Security;
use DH\Auditor\Masking\MaskStrategy;
use Illuminate\Database\Eloquent\Model;

#[Auditable(maxAge: 'P1Y')]                                       // enabled: true by default; maxAge / maxEntries = retention
#[Security(view: ['admin', 'auditor'])]                           // Gate abilities, any of them
#[AuditRoot('company')]                                           // repeatable, dotted relation path (single-valued relations)
#[Ignore(field: 'remember_token')]                                // Eloquent attributes are not properties: use field:
#[Mask(field: 'email', strategy: MaskStrategy::KeyedHash)]        // change kept, values hashed; needs mask_secret
#[Mask(field: 'phone')]                                           // stored as "***"
#[DiffLabel(resolver: CategoryLabel::class, field: 'category_id')] // readable label next to the value
class User extends Model
{
}
```

- `#[Auditable]` alone is enough for a model in a `discover` directory; list it in `entities` to set options or when it
  lives elsewhere. Options of `entities` win option by option; `ignored_columns` and `roots` are merged.
- `#[DiffLabel]` resolvers are built by the container at each use (constructor injection works).
- The model label (`__toString()` or `entity_label_resolver`) is stored in clear: never build it from a masked field.

Docs: https://damienharper.github.io/auditor-docs/auditor-laravel/configuration/attributes ·
https://damienharper.github.io/auditor-docs/auditor-laravel/customization/diff-label-resolvers

## 5. The viewer and its access control

Enable it with `AUDITOR_VIEWER_ENABLED=true` (off by default: no route is registered). Routes, under
`viewer.prefix` and `viewer.middleware`:

| Route name | Path |
|---|---|
| `auditor.index` | `/audit` |
| `auditor.export` | `/audit/export` (`format`: ndjson, json or csv; `entity`, `id`, `from`, `to`, `blame_id`, `anonymize=1`) |
| `auditor.transaction` | `/audit/transaction/{hash}` |
| `auditor.user` | `/audit/user/{id}` |
| `auditor.entity` | `/audit/{entity}/{id?}` (model as `App-Models-Post`) |
| `auditor.revisions` | `/audit/{entity}/{id}/revisions` |
| `auditor.compare` | `/audit/{entity}/{id}/compare` |

Secure it in two layers:

1. **Who may open the viewer**: define the `viewAudit` gate (checked on every viewer and export route, 403 when it
   denies). Without it, any user who passes `viewer.middleware` (`['web', 'auth']`: any logged-in user) gets in.
   ```php
   Gate::define('viewAudit', fn (User $user): bool => $user->is_admin);
   ```
2. **Per model**: `roles.view` (config) or `#[Security(view: [...])]`, checked as Gate abilities of `Auth::user()`.
   The default `RoleChecker` grants access when no `view` roles are set, denies it when roles are set and no user is
   authenticated (console included), and otherwise requires any one of them. It filters the viewer, the export, the
   `Auditor` facade, `HasAuditHistory` and the component.

`read_scope` restricts which entries are read (e.g. the current tenant) everywhere the reader is used.
`viewer.access_log` logs who read or exported what (filter values replaced with `***`), with status, user,
impersonator and IP, in a channel of `config/logging.php`; it is an application log, not an audit of reads.

Reverting an action from the viewer: `viewer.revert_ability` names a Gate ability (to define) and adds a button to the page of
an action, for the users who pass it and see every entry of the action (`view` roles, `read_scope`). The plan is shown before
it is confirmed. From a terminal: `audit:revert`, which checks no ability.

Link to the viewer with the `DH\AuditorLaravel\Viewer\AuditViewerUrlGenerator` service (`generateEntityUrl($model)`,
`generateTransactionUrl($entry->transactionId)`, `generateUserUrl($entry->userId)`; `null` when the viewer cannot show
the page). Publish the views (`--tag=auditor-views`, to `resources/views/vendor/auditor/`) or the texts
(`--tag=auditor-translations`, 9 locales) to customize them: Tailwind classes in the views carry the `dh:` prefix and
use the `dh-*` design tokens; the precompiled `public/vendor/auditor/app.css` only holds the classes the package views
use. Republish the assets after an update (`vendor:publish --tag=auditor-assets --force`, part of `laravel-assets`).
The viewer has no inline script nor style: it works under a strict CSP. The model stream loads older actions by cursor
(`?after=`) and caches its count and filter lists (`viewer.cache`); the technical details of an action are
loaded by `viewer.js` when opened (`?details=`, same origin).

To show a history inside your own pages, load `vendor/auditor/app.css` on the page and render
`<x-auditor::history :model="$post" />`. Attributes: `limit` (default `page_size`), `with` (your own
`DH\AuditorLaravel\History\HistoryElementInterface` elements, sorted with `SortKey::of()`, rendered by `element-view`,
as `Htmlable` or as text), `grouper`, `attached`, `details` (`true` or a Gate ability), `after`, `cursor-parameter`
(default `auditor_after`), `title` and `empty` slots. In a Livewire component, keep the cursor in a property given to
`after` and follow the "Older" link (`a[data-dh-auditor-older]`) in place: its URL is the one of the page before the
update.

To show the viewer in the layout of the application, `viewer.layout` names a view that yields `dh_auditor_content` and
loads `app.css` and `viewer.js`, with `data-dh-auditor-theme="host"` when the page sets its `dark` class itself;
`--dh-header-height` is the height of its fixed header (`4rem` by default).

Phrases: field and model labels come from the `auditor::fields` language file (key `FQCN.field`), phrases from
`auditor::history` (ICU); customize them with `#[AsChangeDescriber]` classes listed in `change_describers`, and bind
`DH\AuditorLaravel\History\AuthorNameResolverInterface` or `ObjectUrlResolverInterface` in the container.

Docs: https://damienharper.github.io/auditor-docs/auditor-laravel/viewer ·
https://damienharper.github.io/auditor-docs/auditor-laravel/histories

## 6. Read the history in code

```php
use DH\AuditorLaravel\Concerns\HasAuditHistory;
use DH\AuditorLaravel\Facades\Auditor;

class Post extends Model { use HasAuditHistory; }

$page = $post->auditHistory()->fetch(20, $request->query('after')); // RootQuery: the post and its roots' entries
$change = $post->lastAuditChange('title');                          // ?Change: who changed it last, when
$entries = Auditor::createQuery(Post::class, ['object_id' => $post->id])->execute(); // list<Entry>
```

All of them go through the `Reader` (`view` roles and `read_scope` apply; a refused model throws
`AccessDeniedException`). On an `Entry`: `$entry->type` is a plain string (`insert`, `update`, `remove`, `associate`,
`dissociate`), `$entry->getDiffs()` the changes, `$entry->username`, `$entry->via` (blame context).

## 7. Customize who, where and what extra

All are config options taking an invokable class name (or a callable). Defaults: `UserProvider` (`Auth::user()`:
identifier, email or identifier as name, class; impersonator from `impersonator_resolver`, as Laravel has none),
`SecurityProvider` (`[Request::ip(), guard]` during HTTP requests, `[null, null]` otherwise; anonymized with
`anonymize_ip`), `RoleChecker`.

```php
use DH\Auditor\User\User;
use DH\Auditor\User\UserInterface;
use DH\Auditor\User\UserProviderInterface;

final readonly class ApiUserProvider implements UserProviderInterface
{
    public function __invoke(): ?UserInterface
    {
        $client = request()->attributes->get('api_client'); // read at call time (Octane)

        return null === $client ? null : new User((string) $client->id, 'API: '.$client->name, $client::class);
    }
}
```

```php
use DH\Auditor\Security\SecurityProviderInterface;   // __invoke(): array  -> [?string $ip, ?string $guard]
use DH\Auditor\Security\RoleCheckerInterface;        // __invoke(string $entity, string $scope): bool  ($scope is 'view')
```

Extra data: `extra_data_provider` returns `?array` for every entry (built-in
`DH\AuditorLaravel\ExtraData\ExtraDataProvider::class` records the route name), or listen to the core event with
Laravel's dispatcher and set `extra_data` to a **JSON string**:

```php
use DH\Auditor\Event\LifecycleEvent;
use Illuminate\Support\Facades\Event;

Event::listen(function (LifecycleEvent $event): void {   // synchronous: never ShouldQueue
    $payload = $event->getPayload();
    if (Order::class !== $payload['entity'] || null === $event->entity) {
        return;
    }
    $existing = null !== $payload['extra_data'] ? json_decode($payload['extra_data'], true, 512, JSON_THROW_ON_ERROR) : [];
    $payload['extra_data'] = json_encode([...$existing, 'channel' => $event->entity->channel], JSON_THROW_ON_ERROR);
    $event->setPayload($payload);
});
```

Blame context ("how" a change was made, stored in the `via` key of the `blame` JSON):

- Artisan commands are blamed automatically: user = command name, `via` = `console`;
- queued jobs (not `sync`) run in a `queue` context and blame the user who dispatched them (`blame_job_dispatcher`);
- Laravel AI: the changes made by the tools of an agent get `via` = `agent` (its name, the tool, the call, the
  invocation) automatically; the person it acts for stays the blamed user;
- your code: inject `DH\Auditor\Blame\BlameContextStack` and wrap the work in
  `$stack->run(new BlameContext('import', 'Batch #42'), fn () => $importer->run())`.

Docs: https://damienharper.github.io/auditor-docs/auditor-laravel/customization (user-provider, security-provider,
role-checker, extra-data, blame-context)

## 8. Artisan commands

| Command | Use |
|---|---|
| `auditor:install` | Publish the config and the viewer assets (`--force` overwrites the config) |
| `auditor:cache` / `auditor:clear` | Cache / forget the discovered models (run by `optimize` / `optimize:clear`) |
| `audit:schema:update` | Create or update the audit tables (also upgrades legacy tables in place) |
| `audit:clean` | Delete old entries (`keep` ISO 8601 duration, default `P12M`; model `max_age` / `max_entries` policies win; `--date`, `--policies`, `--include`, `--exclude`, `--dry-run`, `--dump-sql`, `--force`) |
| `audit:export` | Export entries (`models` argument, `--format`, `--id`, `--from`, `--to`, `--blame-id`, `--anonymize`, `--output`) |
| `audit:revert` | Revert whole actions (transaction ids, or `--agent-run` for everything a run of an AI agent changed): `--dry-run`, `--conflict=refuse\|skip\|overwrite`, `--force` |
| `audit:snapshot` | Record an `insert` entry for existing rows when auditing is added to a populated database (`models` or `--all`, `--batch-size`, `--force`, `--dry-run`) |
| `audit:roots:rebuild` | Index existing entries under their roots after adding `roots` / `#[AuditRoot]` (`--entity`, `--dry-run`) |
| `audit:doctor` | Explain why changes are not audited (`model` argument: column by column); exit 1 on an error, or when the given model is not audited. Writes nothing |
| `audit:cache:clear` | Clear the viewer cache (`--entity=FQCN`) |
| `audit:verify` | Verify the chained audit tables (`models` argument, `--from-last-seal`, `--anchor=FILE`, `--dispatch-events`, `--no-record`, `--format=text\|json`); stores a signed verification record per table unless `--no-record`; exit 1 on a finding, or when a record cannot be stored |
| `audit:checkpoint` | Seal each chained audit table with a signed checkpoint of its last entry (`models` argument), then timestamp the checkpoints (`integrity.timestamp.authorities`); needs `integrity.signing_key`; a table that fails is reported and the others are still sealed (exit code 1) |
| `audit:integrity:adopt` | Chain the entries written before `integrity` was enabled (`models`, `--batch-size`, `--seal`, `--dry-run`, `--abandon` for an adoption that cannot finish, by batches of `--batch-size`); refused once a table has a checkpoint; no checkpoint while one is in progress |
| `audit:integrity:keygen` | Print a new Ed25519 key pair for `integrity.signing_key` / `verify_keys` |
| `audit:mcp` | Read-only MCP server over stdio for AI assistants (`--user=<email or id>`, `--guard`: reads as that user; without it, only models with no `view` role). Needs `auditor.mcp.enabled` and `damienharper/auditor-mcp` |

MCP server (opt-in, `AUDITOR_MCP_ENABLED`): `auditor.mcp` takes `expose_ip` (false), `expose_username` (true),
`expose_extra_data` (false), `redacted_fields` (`email` or `App\Models\User::phone`; not searchable by value),
`value_search` (true), `integrity_status` (true: `get_integrity_status`, whole-table counts whatever the `read_scope`), page limits, `log_channel`, and `http: ['enabled' => true, 'guard' => 'sanctum',
'required_ability' => …]` for the `/audit/mcp` endpoint (needs `symfony/psr-http-message-bridge` and `nyholm/psr7`; the
token guard authenticates the client, 401 + `WWW-Authenticate: Bearer` otherwise; 403 without the ability, the
`viewAudit` gate when no `required_ability` is set and the gate is defined). Docs: https://damienharper.github.io/auditor-docs/auditor-laravel/mcp

Scheduled pruning: set `retention.schedule` (cron) and run the Laravel scheduler (`schedule:run` / `schedule:work`).

Verifiable integrity (opt-in, `AUDITOR_INTEGRITY`): each entry carries `hash` and `previous_hash`, chained per audit
table in the transaction of the change (head locked in `audit_chain`, +2 statements per transaction); run
`audit:schema:update` after turning it on. Seals (`audit:checkpoint`, scheduled by `integrity.checkpoint.schedule`)
are stored in `audit_checkpoint` and dispatched as `CheckpointCreatedEvent` (`Event::listen()`) to be kept elsewhere
(a listener that fails becomes a `CheckpointDispatchException` holding the stored checkpoint); `integrity.anchor.path`
appends them to a file (created empty once, never by the package; relative to the base path, before the listeners of the application, its failure thrown after
them; `audit:checkpoint` appends those missing to an existing file, `audit:verify --anchor` compares, `anchor_unavailable`
for a copy unreadable, or missing while a table has checkpoints), `integrity.timestamp.authorities` (RFC 3161 URLs, through
Guzzle or the bound PSR-18 client) timestamps them, `integrity.verify.schedule` schedules `audit:verify
--dispatch-events` (`ChainVerifiedEvent` per table, `$event->record` the stored verification record). Each
verification is stored in `audit_verification` (signed with the signing key, so a host with the verify keys only runs it with `--no-record`; `verify.record` false or `--no-record`
stores nothing); the viewer (`viewer.integrity`, on by default) shows the state of each chained table from the last
record (verified, violations, not verified, untrusted record; late after two missed runs of `verify.schedule`), a panel
on the model stream and a "Sealed" mark on the actions whose entries the last seal all covers, verifying nothing at page load; the
MCP tool `get_integrity_status` (auditor-mcp 1.1) tells the same. `audit:integrity:adopt` chains the entries written before.
Retention deletes only the start of a chained table (`prune` checkpoint); erase personal data with
`IntegrityManager::recordRedaction()`. PostgreSQL needs `READ COMMITTED`, MariaDB 11.6+ `READ COMMITTED` too. A chained table stays on the connection of
its model (`storage_mapper` elsewhere: refused), and two storages cannot both have a chained audit table of the same
name (refused by `audit:schema:update`). Docs:
https://damienharper.github.io/auditor-docs/auditor-laravel/maintenance/integrity

## 9. Assert the audit in application tests

```php
use DH\AuditorLaravel\Testing\InteractsWithAudits;
use Tests\TestCase;

final class RenameUserTest extends TestCase
{
    use InteractsWithAudits;

    public function test_rename(): void
    {
        $user = User::factory()->create(['name' => 'John']);
        $user->update(['name' => 'Jane']);

        $this->assertAuditCount(1, $user, type: 'update');
        $this->assertAuditFieldChanged($user, 'name', 'John', 'Jane');
        $entries = $this->getAuditEntries($user); // list<Entry>, most recent first
    }
}
```

- Reads without role checks nor `read_scope`: no logged-in user needed. With Pest:
  `pest()->extend(Tests\TestCase::class)->use(InteractsWithAudits::class)->in('Feature');`.
- Works with `RefreshDatabase` and `DatabaseTransactions`: the entries are written inside the test transaction.
- Values are compared as stored in the diff: a `#[DiffLabel]` value is `['label' => …, 'value' => …]`, a `#[Mask]`
  value is masked, a date is a string, an insert records fields from `null`. A JSON field recorded as a deep diff has
  no old/new: read it with `getAuditEntries()`.

Docs: https://damienharper.github.io/auditor-docs/auditor-laravel/testing

## Why is a change not audited?

1. `php artisan audit:doctor` (or `audit:doctor Post`), in the environment that has the problem.
2. With `fruitcake/laravel-debugbar` 4, the "Auditor" tab of the request: the writes, the line they come from, and why
   some have no entry (`warning`: probably a mistake).
3. Only audited with `direct_queries` `'audit'` (`UPDATE` and `DELETE`, never `INSERT` nor `upsert()`): query builder and
   raw SQL writes, `saveQuietly()` / `withoutEvents()` / `WithoutModelEvents`, `MassPrunable`, `$touches`.
4. Never audited, whatever the configuration: `attach()`/`detach()`/`sync()` without `->using()`, extra columns of a pivot,
   database cascades and triggers, a change after an observer returned `false`.

Docs: https://damienharper.github.io/auditor-docs/auditor-laravel/troubleshooting

## Common mistakes

- Expecting bulk queries (`Post::query()->update([...])`, `->delete()`) to be audited: they bypass model events (set
  `direct_queries` to `'audit'`, for the model that needs it with `#[Auditable(directQueries: 'audit')]`).
- Using `DatabaseTruncation` in tests, or data migrations, with `direct_queries` `'audit'`: disable auditing around them.
- Many-to-many relations without a custom pivot model (`->using(PostTag::class)`): pivot changes are not audited.
- Leaving the viewer without a `viewAudit` gate: per-model roles only apply to models that declare them.
- Adding `#[Auditable]` in production without `php artisan optimize` (or `auditor:cache`) when the list is cached, or
  without running `migrate` / `audit:schema:update` (writes fail on a missing audit table).
- Closures in `config/auditor.php`: `config:cache` fails; give invokable class names.
- Setting `extra_data` to an array in a `LifecycleEvent` listener (must be a JSON string or `null`), queueing that
  listener, or writing to the audited connection inside it.
- Reading `$payload['id']` outside of a listener of the auditor's dispatcher after its subscriber with `batch_size`
  `'auto'` or > 0: buffered entries have no id (`Event::listen()` listeners never see one anyway); set it to `0`.
- Forgetting to republish `public/vendor/auditor` after an update, or to load `vendor/auditor/app.css` on a page that
  renders `<x-auditor::history>`.
- Installing on Laravel 12 or older: auditor-laravel needs Symfony ^8.1, which only Laravel 13 accepts.
