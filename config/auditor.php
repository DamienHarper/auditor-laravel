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
    | Entities to audit (programmatic configuration)
    |
    | Example:
    |   'entities' => [
    |       App\Models\Post::class => [
    |           'enabled'         => true,
    |           'ignored_columns' => ['updated_at'],
    |           'roles'           => ['view' => ['admin', 'auditor']],
    |       ],
    |   ],
    |
    | Alternatively, use #[DH\Auditor\Attribute\Auditable] on the model class.
    |--------------------------------------------------------------------------
    */
    'entities' => [],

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
    | Role checker callable
    |
    | null = use the default RoleChecker (Gate::allows()).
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
    | Signature: callable(): ?array
    |--------------------------------------------------------------------------
    */
    'extra_data_provider' => null,

    /*
    |--------------------------------------------------------------------------
    | Viewer configuration
    |--------------------------------------------------------------------------
    */
    'viewer' => [
        'enabled'    => env('AUDITOR_VIEWER_ENABLED', false),
        'page_size'  => 50,
        'middleware' => ['web', 'auth'],
        'prefix'     => 'audit',
    ],
];
