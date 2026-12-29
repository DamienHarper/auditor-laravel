<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Enable / disable auditing globally
    |--------------------------------------------------------------------------
    */
    'enabled' => env('AUDITOR_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Timezone for audit timestamps
    |--------------------------------------------------------------------------
    */
    'timezone' => env('AUDITOR_TIMEZONE', 'UTC'),

    /*
    |--------------------------------------------------------------------------
    | Database connection used for listening (auditing)
    |--------------------------------------------------------------------------
    */
    'connection' => env('DB_CONNECTION', 'mysql'),

    /*
    |--------------------------------------------------------------------------
    | Database connection used for storing audit entries.
    | Set to null to use the same connection as 'connection'.
    |--------------------------------------------------------------------------
    */
    'storage_connection' => env('AUDITOR_STORAGE_CONNECTION', null),

    /*
    |--------------------------------------------------------------------------
    | Storage mapper callable (required when using multiple storage connections)
    |
    | Signature: callable(string $entity, array $storageServices): StorageService
    |--------------------------------------------------------------------------
    */
    'storage_mapper' => null,

    /*
    |--------------------------------------------------------------------------
    | Audit table naming
    |--------------------------------------------------------------------------
    | Default audit table: {table_prefix}{entity_table}{table_suffix}
    */
    'table_prefix' => env('AUDITOR_TABLE_PREFIX', ''),
    'table_suffix' => env('AUDITOR_TABLE_SUFFIX', '_audit'),

    /*
    |--------------------------------------------------------------------------
    | Secret of the keyed hashes
    |
    | Keys the values of the fields masked with
    | #[Mask(strategy: MaskStrategy::KeyedHash)]. Required by that strategy.
    |--------------------------------------------------------------------------
    */
    'mask_secret' => env('AUDITOR_MASK_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Globally ignored columns (never audited)
    |--------------------------------------------------------------------------
    */
    'ignored_columns' => [],

    /*
    |--------------------------------------------------------------------------
    | Ignored columns resolver callable
    |
    | Decides per model instance which columns to ignore, on top of the
    | configuration. A callable, or an invokable class resolved from the
    | container (see DH\Auditor\Provider\Eloquent\Auditing\
    | IgnoredColumnsResolverInterface).
    | Signature: callable(Model): list<string>
    |--------------------------------------------------------------------------
    */
    'ignored_columns_resolver' => null,

    /*
    |--------------------------------------------------------------------------
    | Entity label resolver callable
    |
    | Builds the label of a model written in the "source" and "target" blocks
    | of the diffs (default: its string representation, or Class#key).
    | A callable, or an invokable class resolved from the container (see
    | DH\Auditor\Contract\EntityLabelResolverInterface).
    | Signature: callable(Model): ?string
    |--------------------------------------------------------------------------
    */
    'entity_label_resolver' => null,

    /*
    |--------------------------------------------------------------------------
    | Root resolver callable
    |
    | Extra audit roots of a model that no relation path reaches (see
    | #[DH\Auditor\Attribute\AuditRoot] and the 'roots' model option),
    | keyed by a path or a role of your choice. A callable, or an invokable
    | class resolved from the container.
    | Signature: callable(Model): array<string, ?Model>
    |--------------------------------------------------------------------------
    */
    'root_resolver' => null,

    /*
    |--------------------------------------------------------------------------
    | Read scope callable
    |
    | Applied to every query of the reader (viewer, Auditor facade, Reader),
    | to restrict what can be read, e.g. the entries of the current tenant.
    | Its filters are ANDed with those of the caller, who cannot widen them.
    | A callable, or an invokable class resolved from the container.
    | Signature: callable(Query $query, string $entity): void
    |--------------------------------------------------------------------------
    */
    'read_scope' => null,

    /*
    |--------------------------------------------------------------------------
    | Record the last state of a deleted model
    |
    | A "remove" entry records the last value of every audited column.
    |--------------------------------------------------------------------------
    */
    'full_snapshot_on_remove' => env('AUDITOR_FULL_SNAPSHOT_ON_REMOVE', false),

    /*
    |--------------------------------------------------------------------------
    | No audit table for the models disabled by their configuration
    |
    | e.g. #[Auditable(enabled: false)] or 'enabled' => false.
    |--------------------------------------------------------------------------
    */
    'skip_disabled_entities' => env('AUDITOR_SKIP_DISABLED_ENTITIES', false),

    /*
    |--------------------------------------------------------------------------
    | Direct queries
    |
    | The INSERT, UPDATE and DELETE statements that change audited models
    | without their events: Post::query()->update(), Post::query()->insert(),
    | DB::table('posts')->delete(), raw SQL, saveQuietly()…
    |
    | 'ignore' (default): not looked at, their changes are not audited.
    | 'warn': a warning is logged once such a statement has changed rows.
    | 'audit': each row changed gets an entry, marked as direct. The rows are
    | read (and locked) before an UPDATE or a DELETE, and after an UPDATE or
    | an INSERT.
    |
    | With 'audit', direct_queries_max_rows bounds the rows a statement may
    | change, and direct_queries_unsupported tells what becomes of a statement
    | that cannot be audited (too many rows, upsert(), TRUNCATE…):
    | 'throw' refuses it, 'log' runs it without audit and logs a warning.
    | direct_queries_log_channel: a channel of config/logging.php (null: the
    | default channel).
    |
    | A model can have its own 'direct_queries' in 'entities' below, or in
    | #[Auditable(directQueries: 'audit')], whatever this option says.
    |--------------------------------------------------------------------------
    */
    'direct_queries' => env('AUDITOR_DIRECT_QUERIES', 'ignore'),
    'direct_queries_max_rows' => env('AUDITOR_DIRECT_QUERIES_MAX_ROWS', 1000),
    'direct_queries_unsupported' => env('AUDITOR_DIRECT_QUERIES_UNSUPPORTED', 'throw'),
    'direct_queries_log_channel' => env('AUDITOR_DIRECT_QUERIES_LOG_CHANNEL'),

    /*
    |--------------------------------------------------------------------------
    | Batch INSERT
    |
    | 'auto' (default): the entries of the transaction being committed are
    | buffered by 500 and written with multi-row INSERTs, right before the
    | COMMIT, unless something can read their 'id' (a LifecycleEvent listener
    | of the auditor's own dispatcher after its subscriber, another storage
    | provider): then one INSERT each. 0: always one INSERT per entry. A
    | positive value: buffered by that number, whatever reads them (100 to
    | 1000 is a good start). In auto-commit mode, the entries of a change are
    | written right after it. A buffered entry gets no 'id' in its
    | LifecycleEvent payload (Event::listen() listeners never see one: they
    | run before the write, so they do not stop the buffering).
    |--------------------------------------------------------------------------
    */
    'batch_size' => env('AUDITOR_BATCH_SIZE', 'auto'),

    /*
    |--------------------------------------------------------------------------
    | Compressed audit columns (MariaDB only)
    |
    | Stores the 'diffs' and 'extra_data' columns compressed (JSON COMPRESSED).
    | No effect on MySQL, PostgreSQL and SQLite. Run audit:schema:update (or
    | migrate) after changing it to convert the existing audit tables.
    |--------------------------------------------------------------------------
    */
    'compression' => env('AUDITOR_COMPRESSION', false),

    /*
    |--------------------------------------------------------------------------
    | Entities to audit (programmatic configuration)
    |
    | Example:
    |   'entities' => [
    |       App\Models\Post::class => [
    |           'enabled'         => true,
    |           'ignored_columns' => ['updated_at'],
    |           'audited_columns' => ['title', 'status'], // allowlist (null: all)
    |           'roles'           => ['view' => ['admin', 'auditor']],
    |           // readable labels next to the values, as #[DiffLabel]
    |           'diff_label_resolvers' => ['category_id' => CategoryLabel::class],
    |           // also in the history of its author, as #[AuditRoot]
    |           'roots' => ['author'],
    |           // retention policy, applied by audit:clean (as #[Auditable(maxAge:, maxEntries:)])
    |           'max_age'     => 'P2Y',   // ISO 8601 duration
    |           'max_entries' => 10000,   // keep the N most recent entries
    |           // (null turns off the value of the attribute)
    |           // hash chain of its entries, whatever 'integrity.enabled'
    |           // (as #[Auditable(integrity: true)]; null keeps the attribute)
    |           'integrity'   => true,
    |       ],
    |   ],
    |
    | Models marked with #[DH\Auditor\Attribute\Auditable] in the 'discover'
    | directories are added; list a model here to set its options.
    |--------------------------------------------------------------------------
    */
    'entities' => [],

    /*
    |--------------------------------------------------------------------------
    | Scheduled pruning
    |
    | 'schedule': a cron expression ("0 3 * * *", "@daily") that schedules
    | "audit:clean --policies": only the retention policies of the models
    | ('max_age', 'max_entries') apply, a model without policy is left
    | alone, unless 'default_max_age' (ISO 8601 duration) is set. Off when
    | null. Needs the Laravel scheduler (schedule:run or schedule:work).
    |--------------------------------------------------------------------------
    */
    'retention' => [
        'schedule' => env('AUDITOR_RETENTION_SCHEDULE'),
        'default_max_age' => env('AUDITOR_RETENTION_DEFAULT_MAX_AGE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Verifiable integrity (hash chain and signed checkpoints)
    |
    | 'enabled': each entry of the audit tables of the models carries the hash
    | of its content linked to the entry before it, written in the audited
    | transaction; "php artisan audit:verify" finds a modified, deleted,
    | inserted or reordered entry. Run audit:schema:update (or migrate) after
    | turning it on. PostgreSQL needs READ COMMITTED (the default) and
    | MariaDB 11.6+ READ COMMITTED or innodb_snapshot_isolation=OFF.
    | 'signing_key': base64 Ed25519 secret key of the checkpoints (generated by
    | "php artisan audit:integrity:keygen"); 'verify_keys': public keys of the
    | former signing keys (comma-separated in the environment).
    | 'checkpoint.schedule': a cron expression ("@hourly", "0 * * * *") that schedules
    | "audit:checkpoint" (a signed seal of each chained table); needs the
    | signing key and the Laravel scheduler. Off when null.
    | 'timestamp.authorities': RFC 3161 authorities that timestamp each
    | checkpoint ("https://freetsa.org/tsr", ['url' => …, 'policy' => …,
    | 'name' => …], or ['class' => a TimestampAuthorityInterface]; comma-
    | separated URLs in the environment), through the PSR-18 client bound in
    | the container or Guzzle; 'trusted_certificates': the PEM files of their
    | root certificates, to verify the timestamps (relative to the base path).
    | 'anchor.path': a file each checkpoint is appended to once committed
    | (put it on a write-once storage, create it empty once; relative to the
    | base path), compared by "audit:verify --anchor";
    | 'anchor.publishers': other CheckpointPublisherInterface classes.
    | 'verify.schedule': a cron expression ("@daily") that schedules
    | "audit:verify" (against 'anchor.path' when set): a ChainVerifiedEvent
    | per table, for Event::listen(). Off when null. 'verify.record': store a
    | verification record of each table (signed with the signing key), which
    | the viewer shows; false for a read-only database user ("--no-record").
    |--------------------------------------------------------------------------
    */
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

    /*
    |--------------------------------------------------------------------------
    | Model discovery
    |
    | Directories scanned for the Eloquent models marked with
    | #[DH\Auditor\Attribute\Auditable], added to 'entities'. An empty array
    | turns the discovery off. "php artisan optimize" (or auditor:cache)
    | caches the list.
    |--------------------------------------------------------------------------
    */
    'discover' => [
        app_path('Models'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Update the audit tables after "php artisan migrate"
    |
    | Creates or updates the audit tables once the migrations have run (also
    | when none was pending), so that deployments and RefreshDatabase get
    | them. Set to false to run "php artisan audit:schema:update" yourself.
    |--------------------------------------------------------------------------
    */
    'update_schema_on_migrate' => env('AUDITOR_UPDATE_SCHEMA_ON_MIGRATE', true),

    /*
    |--------------------------------------------------------------------------
    | User provider callable
    |
    | null = use the default UserProvider (Auth::user() → AuditorUserInterface).
    | Provide a callable, or an invokable class resolved from the container.
    |--------------------------------------------------------------------------
    */
    'user_provider' => null,

    /*
    |--------------------------------------------------------------------------
    | Impersonator resolver callable
    |
    | Laravel has no impersonation of its own: return the user impersonating
    | the authenticated one (an Authenticatable), or null. Stored as the
    | impersonator of the blame. Used by the default user provider only.
    | Signature: callable(): ?Authenticatable
    |--------------------------------------------------------------------------
    */
    'impersonator_resolver' => null,

    /*
    |--------------------------------------------------------------------------
    | Security provider callable
    |
    | null = use the default SecurityProvider: client IP (Request::ip(), with
    | the trusted proxies) and guard of the current HTTP request.
    | Provide a callable, or an invokable class resolved from the container.
    | Signature: callable(): array{0: ?string, 1: ?string}
    |--------------------------------------------------------------------------
    */
    'security_provider' => null,

    /*
    |--------------------------------------------------------------------------
    | Anonymize the client IP
    |
    | Stores 192.168.1.0 for 192.168.1.42 (the last 8 bytes of an IPv6 are
    | zeroed), whatever the security provider.
    |--------------------------------------------------------------------------
    */
    'anonymize_ip' => env('AUDITOR_ANONYMIZE_IP', false),

    /*
    |--------------------------------------------------------------------------
    | Role checker callable
    |
    | null = use the default RoleChecker (Gate::allows()): without user, a
    | model that sets roles is refused.
    | Provide a callable, or an invokable class resolved from the container.
    |--------------------------------------------------------------------------
    */
    'role_checker' => null,

    /*
    |--------------------------------------------------------------------------
    | Extra data provider callable
    |
    | Called for every audit entry. Inject custom context into extra_data.
    | A callable, or an invokable class resolved from the container.
    | DH\AuditorLaravel\ExtraData\ExtraDataProvider::class records the name
    | of the route of the HTTP request.
    | Signature: callable(): ?array
    |--------------------------------------------------------------------------
    */
    'extra_data_provider' => null,

    /*
    |--------------------------------------------------------------------------
    | Blame the user who dispatched a queued job
    |
    | The current user travels with the job (hidden data of Laravel's
    | Context) and is blamed for the changes the job makes in a worker.
    |--------------------------------------------------------------------------
    */
    'blame_job_dispatcher' => env('AUDITOR_BLAME_JOB_DISPATCHER', true),

    /*
    |--------------------------------------------------------------------------
    | Viewer configuration
    |
    | The audit viewer, under /{prefix}. Define the "viewAudit" gate to choose
    | who can open it; the "view" roles of a model still apply.
    |
    | cache: the number of actions, the filter lists and the activity graph
    | are kept "ttl" seconds in a cache store (null: the default store; clear
    | them with "php artisan audit:cache:clear"). false turns it off.
    |
    | activity_graph: the activity of the last 1 to 30 days on the home page,
    | at the bottom of each model card or inline next to its name. false turns
    | it off.
    |
    | domain: the domain of its URLs (null: any).
    |
    | layout: the view the pages extend, which yields "dh_auditor_content"
    | (null: the layout of the package).
    |
    | access_log: one line per request of the viewer and of the export, who
    | read or exported what (filter values left out), in a log channel of
    | config/logging.php (null: the default channel).
    |
    | integrity: when audit tables are chained, the state of each chained audit
    | table on the home page and on the page of its models, as the last
    | recorded verification left it, and the actions covered by the last
    | seal marked "sealed" (nothing is verified when a page loads).
    |
    | revert_ability: the Gate ability of the users who may revert an action
    | from its page, such as "revertAudit" (null: the viewer writes nothing).
    |--------------------------------------------------------------------------
    */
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

    /*
    |--------------------------------------------------------------------------
    | MCP server
    |
    | The read-only MCP (Model Context Protocol) server of the audit log, for
    | AI assistants (needs damienharper/auditor-mcp): the "audit:mcp" command
    | (stdio) and, with "http", an endpoint at /{viewer prefix}/mcp (needs
    | symfony/psr-http-message-bridge and nyholm/psr7). Model roles and the
    | read scope apply to the user the server reads as.
    |
    | Limits: entries per page by default and at most, entries "diff_between"
    | reads, string values truncated beyond "max_value_length" (0: never).
    | Privacy: IP addresses, user names and extra data returned or not, fields
    | whose values are replaced with "[redacted]" ("email" for every model,
    | "App\Models\User::phone" for one), searches by field value allowed.
    | log_channel: a channel of config/logging.php for the messages of the
    | MCP SDK (null: not logged).
    |
    | http: "guard" authenticates the client (a token guard: the endpoint has
    | no session nor CSRF token; null: the default guard), after the
    | "middleware". The endpoint answers 401 without user, 403 when the user
    | does not pass the "required_ability" Gate ability (null: the
    | "viewAudit" ability of the viewer when it is defined, any user
    | otherwise).
    |--------------------------------------------------------------------------
    */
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

    /*
    |--------------------------------------------------------------------------
    | Change describers
    |
    | Classes implementing DH\AuditorLaravel\History\ChangeDescriberInterface,
    | marked #[DH\AuditorLaravel\Attribute\AsChangeDescriber]: they tell the
    | changes of a model, or of one of its attributes, in the viewer histories.
    | Built by the container at each use.
    |--------------------------------------------------------------------------
    */
    'change_describers' => [],
];
