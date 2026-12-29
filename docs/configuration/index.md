---
description: "Reference of every option of config/auditor.php: models, discovery, providers and resolvers, retention, masks, viewer and phrases, and their env variables."
---

# Configuration Reference

> **All configuration options available in auditor-laravel**

This section covers all configuration options for auditor-laravel.

## 📁 Configuration File

All configuration is done in `config/auditor.php`, published via:

```bash
php artisan vendor:publish --tag=auditor-config
```

## 🔍 Quick Reference

<!-- reference:config -->
```php
// config/auditor.php
return [
    'enabled' => env('AUDITOR_ENABLED', true),
    'timezone' => env('AUDITOR_TIMEZONE', 'UTC'),
    'connection' => env('DB_CONNECTION', 'mysql'),
    'storage_connection' => env('AUDITOR_STORAGE_CONNECTION', null),
    'storage_mapper' => null,
    'table_prefix' => env('AUDITOR_TABLE_PREFIX', ''),
    'table_suffix' => env('AUDITOR_TABLE_SUFFIX', '_audit'),
    'mask_secret' => env('AUDITOR_MASK_SECRET'),
    'ignored_columns' => [],
    'ignored_columns_resolver' => null,
    'entity_label_resolver' => null,
    'root_resolver' => null,
    'read_scope' => null,
    'full_snapshot_on_remove' => env('AUDITOR_FULL_SNAPSHOT_ON_REMOVE', false),
    'skip_disabled_entities' => env('AUDITOR_SKIP_DISABLED_ENTITIES', false),
    'direct_queries' => env('AUDITOR_DIRECT_QUERIES', 'ignore'),
    'direct_queries_max_rows' => env('AUDITOR_DIRECT_QUERIES_MAX_ROWS', 1000),
    'direct_queries_unsupported' => env('AUDITOR_DIRECT_QUERIES_UNSUPPORTED', 'throw'),
    'direct_queries_log_channel' => env('AUDITOR_DIRECT_QUERIES_LOG_CHANNEL'),
    'batch_size' => env('AUDITOR_BATCH_SIZE', 'auto'),
    'compression' => env('AUDITOR_COMPRESSION', false),
    'entities' => [],
    'retention' => [
        'schedule' => env('AUDITOR_RETENTION_SCHEDULE'),
        'default_max_age' => env('AUDITOR_RETENTION_DEFAULT_MAX_AGE'),
    ],
    'integrity' => [
        'enabled' => env('AUDITOR_INTEGRITY', false),
        'signing_key' => env('AUDITOR_INTEGRITY_SIGNING_KEY'),
        'verify_keys' => env('AUDITOR_INTEGRITY_VERIFY_KEYS', []),
        'checkpoint' => [
            'schedule' => env('AUDITOR_INTEGRITY_SCHEDULE'),
        ],
        'timestamp' => [
            'authorities' => env('AUDITOR_INTEGRITY_TIMESTAMP_AUTHORITIES', []),
            'trusted_certificates' => env('AUDITOR_INTEGRITY_TIMESTAMP_CERTIFICATES', []),
            'untrusted_certificates' => [],
        ],
        'anchor' => [
            'path' => env('AUDITOR_INTEGRITY_ANCHOR'),
            'publishers' => [],
        ],
        'verify' => [
            'schedule' => env('AUDITOR_INTEGRITY_VERIFY_SCHEDULE'),
            'from_last_seal' => env('AUDITOR_INTEGRITY_VERIFY_FROM_LAST_SEAL', false),
            'record' => env('AUDITOR_INTEGRITY_VERIFY_RECORD', true),
        ],
    ],
    'discover' => [
        app_path('Models'),
    ],
    'update_schema_on_migrate' => env('AUDITOR_UPDATE_SCHEMA_ON_MIGRATE', true),
    'user_provider' => null,
    'impersonator_resolver' => null,
    'security_provider' => null,
    'anonymize_ip' => env('AUDITOR_ANONYMIZE_IP', false),
    'role_checker' => null,
    'extra_data_provider' => null,
    'blame_job_dispatcher' => env('AUDITOR_BLAME_JOB_DISPATCHER', true),
    'viewer' => [
        'enabled'        => env('AUDITOR_VIEWER_ENABLED', false),
        'page_size'      => 50,
        'middleware'     => ['web', 'auth'],
        'prefix'         => 'audit',
        'domain'         => null,
        'layout'         => null,
        'cache'          => [
            'enabled' => true,
            'store'   => null,
            'ttl'     => 300,
        ],
        'activity_graph' => [
            'enabled' => env('AUDITOR_VIEWER_ACTIVITY_GRAPH', true),
            'days'    => 30,
            'layout'  => 'bottom',
        ],
        'access_log'     => [
            'enabled' => env('AUDITOR_VIEWER_ACCESS_LOG', false),
            'channel' => env('AUDITOR_VIEWER_ACCESS_LOG_CHANNEL'),
        ],
        'integrity'      => env('AUDITOR_VIEWER_INTEGRITY', true),
        'revert_ability' => null,
    ],
    'mcp' => [
        'enabled'           => env('AUDITOR_MCP_ENABLED', false),
        'default_limit'     => 20,
        'max_limit'         => 100,
        'max_diff_entries'  => 500,
        'max_value_length'  => 500,
        'expose_ip'         => false,
        'expose_username'   => true,
        'expose_extra_data' => false,
        'redacted_fields'   => [],
        'value_search'      => true,
        'integrity_status'  => true,
        'log_channel'       => env('AUDITOR_MCP_LOG_CHANNEL'),
        'http'              => [
            'enabled'          => env('AUDITOR_MCP_HTTP_ENABLED', false),
            'middleware'       => ['api'],
            'guard'            => 'sanctum',
            'required_ability' => null,
        ],
    ],
    'change_describers' => [],
];
```
<!-- /reference -->

> [!NOTE]
> The callable options (`ignored_columns_resolver`, `entity_label_resolver`, `root_resolver`, `read_scope`, `user_provider`, `impersonator_resolver`,
> `security_provider`, `role_checker`, `extra_data_provider`) take a callable or the name of an invokable class. A class
> is built by the container once, when the configuration is loaded: under Octane, read the request, the user or the
> locale when it is called (`request()`, `Auth::user()`, `app()->getLocale()`) rather than in its constructor. Prefer
> class names to closures: a closure prevents `php artisan config:cache`.

## ⚙️ Global Options

### enabled

| Type   | Default | Description                    |
|--------|---------|--------------------------------|
| `bool` | `true`  | Enable or disable all auditing |

```php
'enabled' => true,
```

Environment values are read as booleans: `AUDITOR_ENABLED=false` (or `0`, `off`, `no`) disables auditing; any other
value leaves it on.

When `false`, no changes are audited until re-enabled at runtime.

### timezone

| Type     | Default | Description                   |
|----------|---------|-------------------------------|
| `string` | `'UTC'` | Timezone for audit timestamps |

```php
'timezone' => 'Europe/Paris',
```

The `created_at` column of the audit entries is written in this timezone, whatever the application's `app.timezone`;
`audit:clean` computes its cutoff in this timezone too. An empty value (`AUDITOR_TIMEZONE=`) means `UTC`; a value
that is not a timezone throws when the configuration is loaded.

### connection

| Type     | Default              | Description                                   |
|----------|----------------------|-----------------------------------------------|
| `string` | `env('DB_CONNECTION')` | Database connection used to listen for changes |

```php
'connection' => 'mysql',
```

This is the connection on which Eloquent model events are tracked.

### storage_connection

| Type            | Default | Description                                          |
|-----------------|---------|------------------------------------------------------|
| `string\|null`  | `null`  | Database connection for storing audit entries        |

```php
'storage_connection' => 'audit_db',
```

When `null`, audit entries are stored on the same connection as `connection`.

> [!NOTE]
> See [Storage Configuration](storage.md) for details on using a dedicated audit database.

### storage_mapper

| Type            | Default | Description                                              |
|-----------------|---------|----------------------------------------------------------|
| `callable\|null`| `null`  | Routes entities to specific storage connections          |

Required when you configure multiple storage connections and need custom routing logic.

```php
'storage_mapper' => App\Audit\StorageMapper::class,
```

> [!NOTE]
> See [Storage Configuration](storage.md) for details.

### table_prefix / table_suffix

| Option           | Type     | Default    | Description                  |
|------------------|----------|------------|------------------------------|
| `table_prefix`   | `string` | `''`       | Prefix for audit table names |
| `table_suffix`   | `string` | `'_audit'` | Suffix for audit table names |

```php
'table_prefix' => 'audit_',
'table_suffix' => '',
```

Example: Model table `posts` → Audit table `audit_posts`

### mask_secret

| Type           | Default                      | Description                          |
|----------------|------------------------------|--------------------------------------|
| `string\|null` | `env('AUDITOR_MASK_SECRET')` | Secret of the keyed hashes of masks  |

Keys the values of the fields masked with `#[Mask(strategy: MaskStrategy::KeyedHash)]`: required by that strategy,
whose models otherwise throw at their first change. An empty value means no secret.

```dotenv
AUDITOR_MASK_SECRET=change-me
```

> [!TIP]
> See [Entity Attributes](attributes.md#-mask) for `#[Mask]`, and [The mask secret](https://damienharper.github.io/auditor-docs/auditor/concepts/masking#-the-mask-secret) for where to keep the
> secret and what changing it does.

### ignored_columns

| Type    | Default | Description                                          |
|---------|---------|------------------------------------------------------|
| `array` | `[]`    | Columns to ignore globally across all audited models |

```php
'ignored_columns' => [
    'created_at',
    'updated_at',
    'remember_token',
],
```

### ignored_columns_resolver

| Type                     | Default | Description                                                     |
|--------------------------|---------|-----------------------------------------------------------------|
| `callable\|string\|null` | `null`  | Returns the columns to ignore for a given model instance        |

`ignored_columns` and the model options apply to every instance of a model. To decide per instance, implement
`DH\Auditor\Provider\Eloquent\Auditing\IgnoredColumnsResolverInterface` (or pass any callable with its signature):

```php
namespace App\Audit;

use App\Models\Document;
use DH\Auditor\Provider\Eloquent\Auditing\IgnoredColumnsResolverInterface;
use Illuminate\Database\Eloquent\Model;

final class DocumentIgnoredColumns implements IgnoredColumnsResolverInterface
{
    public function __invoke(Model $model): array
    {
        // the content of a draft is not audited
        return $model instanceof Document && $model->is_draft ? ['content'] : [];
    }
}
```

```php
'ignored_columns_resolver' => App\Audit\DocumentIgnoredColumns::class,
```

The resolver can only ignore more columns: it never audits a column ignored by the configuration or left out of
`audited_columns`.

### entity_label_resolver

| Type                     | Default | Description                                                  |
|--------------------------|---------|--------------------------------------------------------------|
| `callable\|string\|null` | `null`  | Builds the label of a model written in the diffs             |

The `source` and `target` blocks of a diff hold a label of the model: its string representation when its class
defines `__toString()`, otherwise `App\Models\Invoice#42`. This option builds it yourself: a callable, or an
invokable class resolved from the container, implementing `DH\Auditor\Contract\EntityLabelResolverInterface`
(`callable(Model): ?string`, null keeps the default label).

```php
'entity_label_resolver' => App\Audit\ModelLabel::class,
```

The label is written in clear when the entries are written: keep masked values out of it. See
[Diff Label Resolvers](../customization/diff-label-resolvers.md#-labels-of-the-models).

### root_resolver

| Type                     | Default | Description                                                  |
|--------------------------|---------|--------------------------------------------------------------|
| `callable\|string\|null` | `null`  | Extra audit roots of a model that no relation path reaches   |

[`#[AuditRoot]`](attributes.md#-auditroot) and the `roots` model option follow relations. When a root cannot be reached
that way (a root computed from several columns, a model of another connection…), this callable returns extra roots of
a model, keyed by a path or a role of your choice (`callable(Model): array<string, ?Model>`):

```php
namespace App\Audit;

use App\Models\Customer;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Model;

final class PaymentRoots
{
    public function __invoke(Model $model): array
    {
        return $model instanceof Payment ? ['customer' => Customer::find($model->meta['customer_id'] ?? null)] : [];
    }
}
```

```php
'root_resolver' => App\Audit\PaymentRoots::class,
```

- It is called for every change of every audited model: return an empty array for a model without extra roots; a
  null root is skipped. Anything else than an array of models keyed by a non-empty string throws, which rolls the
  transaction back. Use names as keys: PHP turns a numeric string such as `'2024'` into an integer, which is refused.
- With a resolver, every audited model counts as having roots: run `audit:schema:update` (or `migrate`) after setting
  it on an application that had no root yet, since writing an entry fails until the index table exists.
- Its roots cannot be replayed by `audit:roots:rebuild`, which keeps them.

### read_scope

| Type                     | Default | Description                                                      |
|--------------------------|---------|------------------------------------------------------------------|
| `callable\|string\|null` | `null`  | Restricts every query of the reader, for instance to one tenant  |

This callable is applied to every query the reader creates: the [viewer](../viewer/index.md), the `Auditor` facade and
the `Reader` (`createQuery()`, `getLastChanges()`, `getFieldHistory()`, the transaction queries…). It receives the
query and the class of the model it reads (`callable(Query $query, string $entity): void`), and adds filters to the
query, for instance to keep the entries written by the members of the current team:

```php
namespace App\Audit;

use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;

final class TeamScope
{
    public function __invoke(Query $query, string $entity): void
    {
        $members = auth()->user()?->team?->members()->pluck('id')->map(strval(...))->all() ?? [];

        // no member (no user, no team): an id that matches no entry
        $query->addFilter(new SimpleFilter(Query::USER_ID, [] === $members ? [''] : $members));
    }
}
```

```php
'read_scope' => App\Audit\TeamScope::class,
```

To keep the entries of the current tenant, record the tenant in the extra data of the entries with an
[extra data provider](../customization/extra-data.md), and filter on it with a `JsonFilter`:

```php
namespace App\Audit;

final class TenantExtraData
{
    public function __invoke(): ?array
    {
        $tenant = auth()->user()?->tenant_id;

        return null === $tenant ? null : ['tenant' => (string) $tenant];
    }
}
```

```php
namespace App\Audit;

use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\JsonFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;

final class TenantScope
{
    public function __invoke(Query $query, string $entity): void
    {
        // strict: refuse to run without native JSON support rather than fall back to approximate LIKE patterns
        $query->addFilter(new JsonFilter('extra_data', 'tenant', (string) auth()->user()?->tenant_id, strict: true));
    }
}
```

```php
'extra_data_provider' => App\Audit\TenantExtraData::class,
'read_scope'          => App\Audit\TenantScope::class,
```

Native JSON support is needed (MySQL 5.7, MariaDB 10.2.3, PostgreSQL 9.4, SQLite 3.38 or later); see
[Filtering by Extra Data](../customization/extra-data.md#-filtering-by-extra-data-jsonfilter).

- The filters of the scope are ANDed with those of the caller, even on the same column, and `resetQueryPart('filters')`
  keeps them: a caller cannot widen the scope.
- Read the user, the team or the tenant when the scope is called, not in its constructor: the class is built once,
  when the configuration is loaded (see the note on callable options above).
- `audit:export` reads through the reader, so the scope applies to it (read the tenant from the command's context, or
  let the scope through in the console). The other commands do not: `audit:clean` deletes the old entries of every
  tenant, `audit:snapshot` snapshots every row and `audit:roots:rebuild` indexes every entry.

### full_snapshot_on_remove

| Type   | Default | Description                                                       |
|--------|---------|-------------------------------------------------------------------|
| `bool` | `false` | Record the last value of every audited column of a deleted model  |

By default, a `remove` entry only identifies the deleted model (`getDiffSource()`), with empty changes. With this
option (`AUDITOR_FULL_SNAPSHOT_ON_REMOVE=true`), it also records every audited column as `old`, with `new` set to
`null`: the last state of the deleted model is kept. Remove entries get larger.

### skip_disabled_entities

| Type   | Default | Description                                                     |
|--------|---------|-----------------------------------------------------------------|
| `bool` | `false` | No audit table for the models disabled by their configuration   |

A model disabled by its configuration (`'enabled' => false`, `#[Auditable(enabled: false)]`) still gets an audit table,
so that auditing can be turned on at runtime. With this option (`AUDITOR_SKIP_DISABLED_ENTITIES=true`), it gets none:
`audit:schema:update` does not create it, `audit:clean` and the viewer leave the model out.

> [!WARNING]
> An audit table created before the option was turned on is left as it is: it is no longer cleaned by `audit:clean`
> nor shown in the viewer. Clean or drop it yourself, or keep the model enabled while its history matters.

### direct_queries / direct_queries_max_rows / direct_queries_unsupported / direct_queries_log_channel

| Option                       | Type                        | Default    | Description                                                              |
|------------------------------|-----------------------------|------------|--------------------------------------------------------------------------|
| `direct_queries`             | `ignore`, `warn` or `audit` | `ignore`   | What to do with the `INSERT`, `UPDATE` and `DELETE` queries that fire no model event |
| `direct_queries_max_rows`    | `int` (≥ 1)                 | `1000`     | With `audit`: a query that changes more rows cannot be audited           |
| `direct_queries_unsupported` | `throw` or `log`            | `throw`    | With `audit`: what to do with a query that cannot be audited             |
| `direct_queries_log_channel` | `?string`                   | `null`     | Channel of `config/logging.php` for the warnings (`null`: the default one) |

auditor hears the events of the models. A query that changes their rows without these events is not audited by default:
`Post::query()->where(…)->update([…])`, `Post::query()->insert([…])`, `$post->comments()->delete()`, `DB::table('posts')`,
raw SQL, `saveQuietly()`.
These options make auditor look at those **direct queries**:

- `warn` logs a warning once such a query has changed rows, naming the table, the models, the number of rows and the SQL
  (its literals replaced with `?`, its bindings left out);
- `audit` audits the rows it changes: they are read before an `UPDATE` or a `DELETE` (locked with `FOR UPDATE`), after an
  `UPDATE` or an `INSERT`, then written as the entries the models would have given, in the same transaction, marked
  `"direct": true` (`$entry->isDirect()`). A query that cannot be audited is refused with an `UnauditableQueryException`
  (`throw`), or runs without audit and is logged (`log`): more rows than `direct_queries_max_rows`, `upsert()`, several
  tables, a CTE, `TRUNCATE`, `DB::unprepared()`, a model without a single primary key…

```dotenv
AUDITOR_DIRECT_QUERIES=audit
AUDITOR_DIRECT_QUERIES_MAX_ROWS=5000
AUDITOR_DIRECT_QUERIES_UNSUPPORTED=log
AUDITOR_DIRECT_QUERIES_LOG_CHANNEL=audit
```

**Model by model.** A model can have its own mode, whatever the option says: its `direct_queries` option in
[`entities`](#entities), or `#[Auditable(directQueries: 'audit')]`, the configuration winning. Leave `direct_queries` to
`ignore` and set `audit` on the one model a bulk query changes: only the queries on its table are audited. The three other
options are the same for every model.

**In the viewer**, the actions of such queries carry an `SQL` badge, and their phrase, where it is plain text (the revisions
list, the MCP server), ends with "(SQL query run without model events)". The viewer has no filter to list
these actions only.

**To count these queries**, or to alert on them, listen to the `DirectQueryEvent`, dispatched on Laravel's events once a
query has run (its `sql` holds the literals of the query: do not log it as is where they may be secrets):

```php
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\DirectQueryEvent;
use Illuminate\Support\Facades\Event;

Event::listen(function (DirectQueryEvent $event): void {   // synchronous: never ShouldQueue
    // $event->table, $event->entities, $event->outcome (Reported, Audited or NotAudited), $event->reason, $event->changes
});
```

> [!WARNING]
> Before turning on `audit`, know what it changes:
>
> - **Queries may be refused.** With `throw`, an unusual query on an audited table fails instead of running unaudited: run
>   with `warn` first to find them, or use `log`.
> - **`upsert()` is refused**, as every query that inserts some rows and changes others (`ON CONFLICT … DO UPDATE`,
>   `ON DUPLICATE KEY UPDATE`, `REPLACE`, `MERGE`): use `updateOrCreate()`. On MySQL, so are `insertOrIgnore()` of several
>   rows, and `insertUsing()` with `innodb_autoinc_lock_mode = 2` (the default of MySQL 8).
> - **Not looked at**: the queries on the pivot tables of many-to-many relations, triggers, foreign key cascades, and SQL
>   run on the PDO itself.
> - **On PostgreSQL**, `DB::getPdo()->lastInsertId()` without sequence name gives the id of the audit entry after an
>   `insert()` run outside of a transaction, as after the save of a model: use `insertGetId()`.
> - **Migrations and seeders** run on the same connection: a data migration on an audited table is audited, or refused
>   beyond `direct_queries_max_rows`. Disable auditing for the model around it
>   (`app(EloquentProvider::class)->getConfiguration()->disableAuditFor(Post::class)`, then `enableAuditFor()`).
> - **`DatabaseTruncation`** truncates the audited tables between two tests: see [Testing](../testing.md#direct-queries).
> - **The cost**: one read for a `DELETE`, two for an `UPDATE`, one or two for an `INSERT` on MySQL (none on PostgreSQL,
>   SQLite and MariaDB, whose `RETURNING` gives the rows), and locks held until the end of the transaction. About
>   0.1 ms per row of a bulk query on MySQL and PostgreSQL, 0.4 to 1.5 ms more for a query that changes one row.
>
> [Direct queries](https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/providers/eloquent/direct-queries)
> of the Eloquent provider tells how queries are recognized, everything that is refused, every limit and the measures.

- The values are read in any case; an empty string means the default, and `false` is `ignore`. Anything else throws when
  the application boots.
- The option is read when the application boots: the queries of a model are only watched if the option, or the one of a
  model, was not `ignore` then.

### batch_size

| Type                    | Default  | Description                                                       |
|-------------------------|----------|-------------------------------------------------------------------|
| `'auto'` or `int` (≥ 0) | `'auto'` | Write the audit entries of a transaction with multi-row `INSERT`s |

With `'auto'`, the audit entries of the database transaction being committed are buffered and written by 500 with
multi-row `INSERT`s, right before the `COMMIT` of the outermost transaction: transactions that change many models make
fewer round trips to the database. The entries are written one `INSERT` each instead, as with `0`, when something
could read the `id` of an entry: a listener added to the auditor's Symfony `EventDispatcher` with a priority below
`-1000000` (or at that priority), or another storage provider. Laravel listeners (`Event::listen(LifecycleEvent::class,
…)`) do not count: they run before the entry is written, so they never get an `id`, with or without buffering. A
positive value (`AUDITOR_BATCH_SIZE=500`) buffers by that number, whatever reads the entries; values between `100` and
`1000` are a good start.

- In a transaction, the entries are still written in the same database transaction, and a failure to write them
  fails the commit, which rolls the transaction back.
- In auto-commit mode (a change made outside of `DB::transaction()`), the entries of the change are written right
  after it. The change is already committed then: if its entries cannot be written, it stays without them, whatever
  `batch_size`.
- The `LifecycleEvent` payload of a buffered entry gets no `id`, since the entry is not written yet when it is
  persisted. Set `AUDITOR_BATCH_SIZE=0` if code of yours reads `$payload['id']` in another way.
- The value must be `auto` (any case), or an integer of at least `0` (a string of digits from the environment is fine,
  leading zeros and surrounding spaces included); an empty string means `auto`. Anything else, a number larger than
  PHP can hold included, throws when the configuration is loaded.

See the provider's
[Batch INSERT](https://github.com/DamienHarper/auditor-eloquent-provider/blob/main/docs/providers/eloquent/configuration.md#-batch-insert)
documentation for the per-statement limits and `max_allowed_packet` on MySQL and MariaDB.

### compression

| Type   | Default | Description                                                          |
|--------|---------|----------------------------------------------------------------------|
| `bool` | `false` | Store the `diffs` and `extra_data` columns compressed (MariaDB only) |

On MySQL and MariaDB, audit tables can become the largest tables of a database, almost entirely because of the
`diffs` column. On **MariaDB**, this option (`AUDITOR_COMPRESSION=true`) declares `diffs` and `extra_data` as
compressed columns (`JSON COMPRESSED`): MariaDB compresses and decompresses them transparently, so the viewer, the
`Reader`, `JsonFilter` and JSON functions in SQL keep working unchanged. Compression trades CPU for disk space and
I/O: reads served from memory get slower, reads that hit the disk get faster.

The option has no effect on other platforms: PostgreSQL already compresses large values (TOAST), MySQL and SQLite
have no column compression. MariaDB is detected from the server version, so a `mysql` connection to a MariaDB server
counts.

New audit tables are created compressed. **Existing audit tables are converted** by the next schema update:

```bash
php artisan audit:schema:update
```

`php artisan migrate` does it too, unless [`update_schema_on_migrate`](#update_schema_on_migrate) is off. Converting
rewrites the table, which takes a while on large audit tables. Turning the option off and updating the schema again
converts the columns back, without losing data.

### entities

| Type    | Default | Description                        |
|---------|---------|------------------------------------|
| `array` | `[]`    | Models to audit and their options  |

```php
'entities' => [
    // Simple: all defaults
    App\Models\User::class => [],

    // With options
    App\Models\Post::class => [
        'enabled'         => true,
        'ignored_columns' => ['view_count'],
        'roles'           => [
            'view' => ['admin', 'auditor'],
        ],
    ],

    // Only these columns are audited
    App\Models\Order::class => [
        'audited_columns' => ['status', 'total', 'customer_id'],
    ],
],
```

**Entity options:**

| Option            | Type     | Default | Description                                         |
|-------------------|----------|---------|-----------------------------------------------------|
| `enabled`         | `bool`   | `true`  | Enable/disable auditing for the model               |
| `ignored_columns` | `array`  | `[]`    | Columns to ignore for this model                    |
| `audited_columns` | `?array` | `null`  | Allowlist: only these columns are audited (`null`: all) |
| `roles.view`      | `array`  | `[]`    | Gate abilities required to view audits              |
| `masks`           | `array`  | `[]`    | Masked fields, `field => 'hidden'\|'keyed_hash'`, merged field by field with [`#[Mask]`](attributes.md#-mask) |
| `diff_label_resolvers` | `array` | `[]` | Label resolvers, `field => resolver class` (see [Diff Label Resolvers](../customization/diff-label-resolvers.md)) |
| `roots`           | `array`  | `[]`    | Audit root paths, added to those of [`#[AuditRoot]`](attributes.md#-auditroot) |
| `max_age`         | `?string` | `null` | Retention: entries older than this ISO 8601 duration are deleted by `audit:clean` (see [Retention](../maintenance/retention.md)) |
| `max_entries`     | `?int`   | `null`  | Retention: only the N most recent entries are kept by `audit:clean` (digits accepted) |
| `integrity`       | `?bool`  | `null`  | Chains the entries of the model whatever `integrity.enabled` (`null`: `#[Auditable(integrity:)]`, then `integrity.enabled`; see [Integrity](../maintenance/integrity.md)) |
| `direct_queries`  | `?string` | `null` | `ignore`, `warn` or `audit` for the direct queries on its table (`null`: `#[Auditable(directQueries:)]`, then the [`direct_queries`](#direct_queries--direct_queries_max_rows--direct_queries_unsupported--direct_queries_log_channel) option) |

**Audited columns.** A column is audited when it is not in the global `ignored_columns`, not in the model
`ignored_columns` nor marked with `#[Ignore]`, listed in `audited_columns` (when set) and not returned by the
`ignored_columns_resolver` for that instance. Ignoring always wins over the allowlist.

- With `audited_columns`, an update that only changes other columns writes no audit entry; inserts and removals are
  still audited. `'audited_columns' => []` only records inserts and removals.
- In `config('auditor.entities')`, `ignored_columns` and `audited_columns` must be arrays of column names, as the
  global `ignored_columns`, `roots` an array of relation paths, and `diff_label_resolvers` must map field names to
  resolvers: anything else throws when the configuration is loaded.

**JSON columns.** A column cast to JSON (`array`, `json`, `object`, `collection`, `AsArrayObject`, `AsCollection`) is
recorded as a deep diff: only the keys that changed, nested like the value, and the field is listed under
`deep_diffs` (`$entry->isDeepDiff('options')`). Encrypted casts and masked fields keep their raw value. Keys that only
changed order are not a change.

> [!TIP]
> You can also configure entities via PHP attributes on the model class. See [Entity Attributes](attributes.md).

### discover

| Type    | Default                | Description                                            |
|---------|------------------------|--------------------------------------------------------|
| `array` | `[app_path('Models')]` | Directories scanned for the models marked `#[Auditable]` |

The models found there (subdirectories included) are added to `entities`; a listed model keeps its options. Only
concrete Eloquent models that declare `#[Auditable]` are taken, `#[Auditable(enabled: false)]` included. An empty
array turns the discovery off.

```php
'discover' => [
    app_path('Models'),
    base_path('modules/Billing/Models'),
],
```

Only the files that contain `Auditable` are parsed, and their classes autoloaded: a model must follow the autoload
mapping of Composer (PSR-4), and a file that fails to load is skipped. Without cache, the directories are scanned at
every request: `php artisan optimize` caches the list (`auditor:cache`, written to `bootstrap/cache/auditor.php`) and
`optimize:clear` removes it (`auditor:clear`). While the cache exists, the directories are not scanned: rebuild it
whenever you add or remove `#[Auditable]` or change `discover`.

### update_schema_on_migrate

| Type   | Default | Description                                               |
|--------|---------|-----------------------------------------------------------|
| `bool` | `true`  | Create or update the audit tables after `php artisan migrate` |

The audit tables follow the configuration of the models, not the migrations: they are updated once the migrations
have run, and also when none was pending (a model newly audited). Rollbacks, `--pretend` and the migrations of
another connection than the one of the audited models (`--database=…`, tenant databases) leave them alone. Set it to `false`
(`AUDITOR_UPDATE_SCHEMA_ON_MIGRATE=false`) to run `php artisan audit:schema:update` yourself.

### retention

| Option                      | Type      | Default | Description                                                                |
|-----------------------------|-----------|---------|----------------------------------------------------------------------------|
| `retention.schedule`        | `?string` | `null`  | Cron expression (`'0 3 * * *'`, `'@daily'`) that schedules the pruning     |
| `retention.default_max_age` | `?string` | `null`  | ISO 8601 duration applied by the scheduled pruning to the models without `max_age` |

Nothing is deleted automatically unless `schedule` is set (`AUDITOR_RETENTION_SCHEDULE="0 3 * * *"`). The scheduled
run applies the retention policies of the models only. See [Retention](../maintenance/retention.md).

### integrity

| Option                           | Type               | Default | Description |
|----------------------------------|--------------------|---------|-------------|
| `integrity.enabled`              | `bool`             | `false` | Chains the entries of every audited model (hash of each entry linked to the one before it) |
| `integrity.signing_key`          | `?string`          | `null`  | Base64 Ed25519 secret key of the checkpoints (`php artisan audit:integrity:keygen`) |
| `integrity.verify_keys`          | `array\|string`    | `[]`    | Public keys of the former signing keys (comma-separated in `AUDITOR_INTEGRITY_VERIFY_KEYS`) |
| `integrity.checkpoint.schedule`  | `?string`          | `null`  | Cron expression (`'*/10 * * * *'`) that schedules `audit:checkpoint`; needs `signing_key` |
| `integrity.timestamp.authorities` | `array\|string`  | `[]`    | RFC 3161 authorities timestamping each checkpoint: URLs (comma-separated in `AUDITOR_INTEGRITY_TIMESTAMP_AUTHORITIES`), `['url', 'policy', 'name']` or `['class' => …]` |
| `integrity.timestamp.trusted_certificates` | `array\|string` | `[]` | PEM files of the root certificates of the authorities (comma-separated in `AUDITOR_INTEGRITY_TIMESTAMP_CERTIFICATES`; relative to the base path) |
| `integrity.timestamp.untrusted_certificates` | `array` | `[]` | PEM files of intermediate certificates the timestamps do not include (relative to the base path) |
| `integrity.anchor.path`          | `?string`          | `null`  | File each checkpoint is appended to once committed, relative to the base path; create it empty once (`AUDITOR_INTEGRITY_ANCHOR`) |
| `integrity.anchor.publishers`    | `array`            | `[]`    | Other `CheckpointPublisherInterface` classes each checkpoint is published to |
| `integrity.verify.schedule`      | `?string`          | `null`  | Cron expression that schedules `audit:verify --dispatch-events` (`AUDITOR_INTEGRITY_VERIFY_SCHEDULE`) |
| `integrity.verify.from_last_seal` | `bool`            | `false` | The scheduled verification checks the entries written since the last seal only |
| `integrity.verify.record`        | `bool`             | `true`  | Each verification stores a verification record (signed with the signing key), which the viewer shows (`false`: `--no-record`; `AUDITOR_INTEGRITY_VERIFY_RECORD`, empty: `true`) |

Off by default. Turned on (`AUDITOR_INTEGRITY=true`), the entries are chained in the transaction of the changes, and
`php artisan audit:verify` finds a modified, deleted, inserted or reordered entry; run `audit:schema:update` (or
`migrate`) first, which adds the `hash` and `previous_hash` columns and the `audit_chain`, `audit_checkpoint` and
`audit_verification` tables. `'integrity' => true` is `enabled` alone. A wrong value throws when auditor starts, as a schedule without
signing key. Timestamps, the anchored copy, scheduled verifications and `audit:integrity:adopt` (to chain the entries
written before) are described in [Integrity](../maintenance/integrity.md).

### user_provider

| Type             | Default | Description                                     |
|------------------|---------|-------------------------------------------------|
| `callable\|string\|null` | `null` | Override the default `UserProvider` |

```php
'user_provider' => App\Audit\CustomUserProvider::class,
```

When `null`, the built-in `UserProvider` is used (resolves `Auth::user()`).

`user_provider`, `impersonator_resolver`, `security_provider`, `role_checker`, `extra_data_provider` and `ignored_columns_resolver` take a callable, or the name of an invokable class, resolved
from the service container (its constructor dependencies are injected). Any other value throws an
`InvalidArgumentException` when auditor starts.

> [!TIP]
> See [User Provider Customization](../customization/user-provider.md) for creating custom providers.

### impersonator_resolver

| Type                    | Default | Description                                           |
|-------------------------|---------|-------------------------------------------------------|
| `callable\|string\|null` | `null`  | Returns the user impersonating the authenticated one |

Laravel has no impersonation of its own: the resolver returns the impersonator (an `Authenticatable`) or `null`, and
the built-in `UserProvider` stores it as the `impersonator` of the blame (`id`, `username`, `fqdn`). With
[lab404/laravel-impersonate](https://github.com/404labfr/laravel-impersonate):

```php
'impersonator_resolver' => static function (): ?Illuminate\Contracts\Auth\Authenticatable {
    $manager = app('impersonate');

    return $manager->isImpersonating() ? $manager->getImpersonator() : null;
},
```

A closure prevents `php artisan config:cache`: put the resolver in an invokable class and give its name instead.

### security_provider

| Type                    | Default | Description                                        |
|-------------------------|---------|----------------------------------------------------|
| `callable\|string\|null` | `null`  | Override the default `SecurityProvider`            |

When `null`, the built-in `SecurityProvider` records the client IP (`Request::ip()`) and the guard of the HTTP
request, and nothing outside a request. See [Security Provider](../customization/security-provider.md).

### anonymize_ip

| Type   | Default | Description                                   |
|--------|---------|-----------------------------------------------|
| `bool` | `false` | Store the client IP anonymized                |

The client IP returned by the security provider, built-in or custom, is recorded through Symfony's
`IpUtils::anonymize()` (`AUDITOR_ANONYMIZE_IP=true`): the last byte of an IPv4 address and the last 8 bytes of an IPv6
address are set to zero (`192.168.1.42` is stored as `192.168.1.0`); an IPv4-mapped IPv6 address is treated as IPv4
(`::ffff:192.168.1.42` is stored as `::ffff:192.168.1.0`). A client address that is not an IP (`unix:` behind a socket)
is recorded as it is. The IP addresses recorded before are left as they are.

### role_checker

| Type             | Default | Description                                     |
|------------------|---------|-------------------------------------------------|
| `callable\|string\|null` | `null` | Override the default `RoleChecker` |

```php
'role_checker' => App\Audit\CustomRoleChecker::class,
```

When `null`, the built-in `RoleChecker` is used (delegates to `Gate::allows()`). Without authenticated user, a model
that sets abilities is refused.

> [!TIP]
> See [Role Checker Customization](../customization/role-checker.md) for creating custom checkers.

### extra_data_provider

| Type             | Default | Description                                          |
|------------------|---------|------------------------------------------------------|
| `callable\|string\|null` | `null` | Injects custom context into every audit entry |

```php
'extra_data_provider' => App\Audit\ExtraDataProvider::class,
```

The callable must return `?array`. The built-in `DH\AuditorLaravel\ExtraData\ExtraDataProvider` records the name of the
route of the HTTP request (`{"route": "posts.update"}`), as auditor-bundle's.

> [!TIP]
> See [Extra Data](../customization/extra-data.md) for details and examples.

### blame_job_dispatcher

| Type   | Default | Description                                                    |
|--------|---------|----------------------------------------------------------------|
| `bool` | `true`  | Blame the user who dispatched a queued job for its changes     |

The user is added to the hidden data of Laravel's [Context](https://laravel.com/docs/context), which travels in the
payload of the job (`AUDITOR_BLAME_JOB_DISPATCHER=false` to turn it off). See [Blame Context](../customization/blame-context.md#-queued-jobs).

### mcp

Read-only MCP server of the audit log, for AI assistants: the `audit:mcp` command and, with `mcp.http`, an HTTP
endpoint. Disabled by default (`AUDITOR_MCP_ENABLED`); it needs `damienharper/auditor-mcp`. See
[MCP Server](../mcp/index.md) for its options.

```php
'mcp' => [
    'enabled'         => true,
    'expose_ip'       => false,
    'redacted_fields' => ['email'],
    'http'            => [
        'enabled'          => true,
        'guard'            => 'sanctum',
        'required_ability' => 'useAuditMcp',
    ],
],
```

Invalid values (a limit below its minimum, an unreadable privacy switch, a list that is not one) throw when the
application boots.

## 👁️ Viewer Options

All options under the `viewer` key:

### viewer.enabled

| Type   | Default | Description             |
|--------|---------|-------------------------|
| `bool` | `false` | Enable the audit viewer |

```php
'viewer' => [
    'enabled' => true,
],
```

Environment values are read as booleans (`true`, `1`, `on`, `yes`; `false`, `0`, `off`, `no`, empty), so
`AUDITOR_VIEWER_ENABLED=1` enables the viewer. Any other value disables it.

### viewer.page_size

| Type  | Default | Description              |
|-------|---------|--------------------------|
| `int` | `50`    | Actions per page of the viewer, and of the `<x-auditor::history>` component by default |

An integer string (`'25'`) is accepted; a value below 1 or not an integer falls back to 50.

### viewer.middleware

| Type    | Default           | Description                              |
|---------|-------------------|------------------------------------------|
| `array` | `['web', 'auth']` | Middleware applied to viewer routes      |

```php
'viewer' => [
    'middleware' => ['web', 'auth', 'verified'],
],
```

The `viewAudit` gate, when it is defined, is checked after them on every page: see
[Access Control](../viewer/index.md#-access-control).

### viewer.prefix

| Type     | Default   | Description                     |
|----------|-----------|---------------------------------|
| `string` | `'audit'` | URL prefix for viewer routes    |

```php
'viewer' => [
    'prefix' => 'admin/audit',
],
```

Result: viewer available at `/admin/audit`.

### viewer.domain

| Type           | Default | Description                                      |
|----------------|---------|--------------------------------------------------|
| `string\|null` | `null`  | Domain of the viewer routes (`null`: any domain) |

```php
'viewer' => [
    'domain' => 'admin.example.com',
],
```

The viewer, the export and the [MCP endpoint](#mcp) answer on that domain only, and the links to them from the pages of
the other domains are absolute. A value that is not a host name (with a port, or a `{parameter}`) throws when the
application boots.

### viewer.layout

| Type           | Default | Description                                                              |
|----------------|---------|--------------------------------------------------------------------------|
| `string\|null` | `null`  | View the pages of the viewer extend (`null`: the layout of the package)  |

```php
'viewer' => [
    'layout' => 'layouts.audit',   // resources/views/layouts/audit.blade.php
],
```

The view yields `dh_auditor_content` and loads the assets of the viewer: see
[Custom Layout](../viewer/index.md#custom-layout). A value that is not a string throws when the application boots.

### viewer.cache

| Type          | Default   | Description                                                       |
|---------------|-----------|-------------------------------------------------------------------|
| `array\|bool` | see below | Cache of the action counts, the filter lists and the activity graph |

```php
'viewer' => [
    'cache' => [
        'enabled' => true,
        'store'   => null,    // a store of config/cache.php, null for the default one
        'ttl'     => 300,     // seconds
    ],
],
```

`false` turns the cache off: the actions are then counted on every page load. It applies whether the activity graph is
shown or not. A missing or null key takes its value from `viewer.activity_graph.cache`, where these options were up to
1.2, then its default. See [Cache](../viewer/index.md#-cache).

### viewer.activity_graph

| Type          | Default | Description                                   |
|---------------|---------|-----------------------------------------------|
| `array\|bool` | see below | Activity graph of the overview page         |

```php
'viewer' => [
    'activity_graph' => [
        'enabled' => env('AUDITOR_VIEWER_ACTIVITY_GRAPH', true),
        'days'    => 30,          // 1 to 30
        'layout'  => 'bottom',    // or 'inline'
    ],
],
```

`false` (or `'activity_graph' => env(…)` set to `0`, `off`…) hides the graph. A missing or null key keeps its default, a
`days` value out of range is brought back to 1 or 30, an unknown layout falls back to `bottom`. See
[Activity Graph](../viewer/index.md#-activity-graph).

### viewer.access_log

| Type          | Default | Description                                                         |
|---------------|---------|---------------------------------------------------------------------|
| `array\|bool` | off     | One log line per request of the viewer and of the export            |

```php
'viewer' => [
    'access_log' => [
        'enabled' => env('AUDITOR_VIEWER_ACCESS_LOG', false),
        'channel' => env('AUDITOR_VIEWER_ACCESS_LOG_CHANNEL'),   // a channel of config/logging.php, null for the default one
    ],
],
```

`true` (or `AUDITOR_VIEWER_ACCESS_LOG` set to `1`, `on`…) turns it on, in the default channel; an empty channel is the
default one. See [Access Log](../viewer/index.md#access-log).

### viewer.integrity

| Type   | Default | Description                                                                          |
|--------|---------|--------------------------------------------------------------------------------------|
| `bool` | `true`  | The integrity of the chained audit tables, as the last recorded verifications left it |

```php
'viewer' => [
    'integrity' => env('AUDITOR_VIEWER_INTEGRITY', true),
],
```

When audit tables are chained ([`integrity`](#integrity), or the `integrity` option of a model), the home page lists the chained audit tables with the state of their last
recorded verification, the page of a chained model shows it in a panel, and the actions covered by the last seal are
marked "Sealed". Nothing is verified when a page loads. `false` hides it all (an empty environment value is `true`, a
value that cannot be read as a boolean throws at boot). See
[Integrity](../viewer/index.md#-integrity).

### viewer.revert_ability

| Type      | Default | Description                                                            |
|-----------|---------|------------------------------------------------------------------------|
| `?string` | `null`  | Gate ability of the users who may revert an action from its page       |

```php
'viewer' => [
    'revert_ability' => 'revertAudit',
],
```

`null` or an empty string: the viewer writes nothing, and has no route to revert. See
[Reverting an Action](../viewer/index.md#-reverting-an-action).

## 💬 change_describers

| Type    | Default | Description                                         |
|---------|---------|-----------------------------------------------------|
| `array` | `[]`    | Classes that tell the changes of a model in phrases |

```php
'change_describers' => [
    App\Audit\InitiativeDescriber::class,
],
```

Each class implements `DH\AuditorLaravel\History\ChangeDescriberInterface` and carries
`#[DH\AuditorLaravel\Attribute\AsChangeDescriber]` (the model, and optionally the attribute, it describes). Anything
else, or two describers of the same changes, throws when the viewer first builds its phrases. See
[Phrases](../viewer/index.md#with-php).

## 📝 Complete Example

```php
// config/auditor.php
return [
    'enabled'  => true,
    'timezone' => 'Europe/Paris',

    'connection'         => env('DB_CONNECTION', 'mysql'),
    'storage_connection' => null,

    'table_prefix' => '',
    'table_suffix' => '_audit',

    'ignored_columns' => [
        'created_at',
        'updated_at',
        'remember_token',
    ],

    'entities' => [
        App\Models\User::class => [
            'roles' => ['view' => ['admin']],
        ],

        App\Models\Post::class => [
            'ignored_columns' => ['view_count'],
        ],

        App\Models\Comment::class => [],
    ],

    'user_provider'       => null,
    'role_checker'        => null,
    'extra_data_provider' => null,

    'viewer' => [
        'enabled'    => true,
        'page_size'  => 100,
        'middleware' => ['web', 'auth'],
        'prefix'     => 'audit',
    ],
];
```

## 🔐 Using Environment Variables

```php
'enabled'            => env('AUDITOR_ENABLED', true),
'timezone'           => env('AUDITOR_TIMEZONE', 'UTC'),
'connection'         => env('DB_CONNECTION', 'mysql'),
'storage_connection' => env('AUDITOR_STORAGE_CONNECTION', null),
'table_prefix'       => env('AUDITOR_TABLE_PREFIX', ''),
'table_suffix'       => env('AUDITOR_TABLE_SUFFIX', '_audit'),
'batch_size'         => env('AUDITOR_BATCH_SIZE', 'auto'),
'compression'        => env('AUDITOR_COMPRESSION', false),
'integrity'          => [
    'enabled'     => env('AUDITOR_INTEGRITY', false),
    'signing_key' => env('AUDITOR_INTEGRITY_SIGNING_KEY'),
    'verify_keys' => env('AUDITOR_INTEGRITY_VERIFY_KEYS', []),
    'checkpoint'  => ['schedule' => env('AUDITOR_INTEGRITY_SCHEDULE')],
],
```

Corresponding `.env` entries:

```dotenv
AUDITOR_ENABLED=true
AUDITOR_TIMEZONE=Europe/Paris
AUDITOR_STORAGE_CONNECTION=audit_db
AUDITOR_VIEWER_ENABLED=true
AUDITOR_BATCH_SIZE=500
AUDITOR_COMPRESSION=false
AUDITOR_INTEGRITY=true
AUDITOR_INTEGRITY_SIGNING_KEY=…            # php artisan audit:integrity:keygen
AUDITOR_INTEGRITY_SCHEDULE="*/10 * * * *"
```

---

## 🚀 Next Steps

- 🏷️ [Entity Attributes](attributes.md) - Configure models with PHP attributes
- 🗄️ [Storage Configuration](storage.md) - Multi-database setup
- 🔧 [Customization](../customization/index.md) - Custom providers
