# auditor-laravel

[![Tests](https://github.com/DamienHarper/auditor-laravel/actions/workflows/tests.yml/badge.svg)](https://github.com/DamienHarper/auditor-laravel/actions/workflows/tests.yml)
[![Latest Stable Version](https://poser.pugx.org/damienharper/auditor-laravel/v/stable)](https://packagist.org/packages/damienharper/auditor-laravel)
[![License](https://poser.pugx.org/damienharper/auditor-laravel/license)](https://packagist.org/packages/damienharper/auditor-laravel)

Laravel integration for [`damienharper/auditor`](https://github.com/DamienHarper/auditor) using the Eloquent ORM provider.

## Requirements

- PHP ≥ 8.4
- Laravel 11 or 12

## Installation

```bash
composer require damienharper/auditor-laravel
```

Publish the config file:

```bash
php artisan vendor:publish --tag=auditor-config
```

Create audit tables:

```bash
php artisan audit:schema:update
```

Or publish and run the migration stub:

```bash
php artisan vendor:publish --tag=auditor-migrations
php artisan migrate
```

## Quick start

### 1. Mark your Eloquent models as auditable

```php
use DH\Auditor\Attribute\Auditable;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
class Post extends Model
{
    // ...
}
```

Or use the programmatic configuration in `config/auditor.php`:

```php
'entities' => [
    App\Models\Post::class => [
        'enabled'         => true,
        'ignored_columns' => ['updated_at'],
    ],
],
```

### 2. Create audit tables

```bash
php artisan audit:schema:update
```

### 3. Query audit logs

```php
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;

$reader = app(Reader::class);
$entries = $reader->createQuery(Post::class)->execute();

foreach ($entries as $entry) {
    echo $entry->type;      // 'insert', 'update', 'remove', ...
    echo $entry->objectId;  // entity primary key
    echo $entry->username;  // who made the change
    print_r($entry->getDiffs()); // what changed
}
```

Or use the `Auditor` facade:

```php
use DH\AuditorLaravel\Facades\Auditor;

$entries = Auditor::createQuery(Post::class)->execute();
```

## Configuration

See [`config/auditor.php`](config/auditor.php) for all available options.

Key options:

| Key | Default | Description |
|---|---|---|
| `enabled` | `true` | Enable/disable auditing globally |
| `timezone` | `'UTC'` | Timezone for audit timestamps |
| `connection` | `env('DB_CONNECTION')` | DB connection for listening |
| `storage_connection` | `null` | DB connection for storing (null = same as `connection`) |
| `table_prefix` | `''` | Audit table prefix |
| `table_suffix` | `'_audit'` | Audit table suffix |
| `ignored_columns` | `[]` | Columns never audited |
| `entities` | `[]` | Programmatic entity config |
| `viewer.enabled` | `false` | Enable built-in web viewer |

## Artisan commands

```bash
php artisan audit:schema:update          # create/update audit tables
php artisan audit:clean --keep-days=90   # purge old entries
php artisan audit:clean --entity="App\Models\Post" --keep-days=30
```

## Viewer

Enable the built-in audit viewer in `config/auditor.php`:

```php
'viewer' => [
    'enabled'    => true,
    'page_size'  => 50,
    'middleware' => ['web', 'auth'],
    'prefix'     => 'audit',
],
```

Then visit `/audit` in your application.

Publish and customise the Blade views:

```bash
php artisan vendor:publish --tag=auditor-views
```

## PHP Attributes

Three attributes are available from `DH\Auditor\Attribute\*`:

```php
use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Ignore;
use DH\Auditor\Attribute\Security;

#[Auditable]
#[Security(view: ['admin', 'auditor'])]
class Post extends Model
{
    #[Ignore]
    protected $hidden = ['password'];
}
```

## Many-to-many (pivot) auditing

> **Important**: Pivot events are only captured when the relation uses `->using(CustomPivot::class)`.
> Standard `attach()`/`detach()` calls bypass Eloquent events and are **not** audited.

```php
// In your model:
public function tags(): BelongsToMany
{
    return $this->belongsToMany(Tag::class)->using(PostTagPivot::class);
}

// CustomPivot:
use Illuminate\Database\Eloquent\Relations\Pivot;

class PostTagPivot extends Pivot
{
    // no extra code required
}
```

## Known caveats

- **Doctrine transitive dependency**: `damienharper/auditor` requires `doctrine/dbal` and `doctrine/orm`. These will be installed in any project using this package.
- **Bulk operations not tracked**: `Model::query()->update([...])` bypasses Eloquent events and is not audited.
- **Soft deletes**: Audited as `update` with `extra_data: {soft_delete: true}`. Restore audited as `update` on `deleted_at`.

## License

MIT — see [LICENSE](LICENSE).
