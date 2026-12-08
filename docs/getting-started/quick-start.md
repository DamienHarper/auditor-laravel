# Quick Start

> **Audit your first Eloquent model**

This guide assumes auditor-laravel is [installed](installation.md).

## 🏷️ Mark Your Models as Auditable

```php
use DH\Auditor\Attribute\Auditable;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
class Post extends Model
{
    // ...
}
```

Or list them in `config/auditor.php`:

```php
'entities' => [
    App\Models\Post::class => [
        'enabled'         => true,
        'ignored_columns' => ['updated_at'],
    ],
],
```

See [Entity Attributes](../configuration/attributes.md) for `#[Ignore]` and `#[Security]`.

## 🗄️ Create the Audit Tables

```bash
php artisan audit:schema:update
```

Run it again whenever you audit a new model.

## 🔍 Query the Audit Logs

```php
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;

$reader = app(Reader::class);
$entries = $reader->createQuery(Post::class)->execute();

foreach ($entries as $entry) {
    echo $entry->type;      // 'insert', 'update', 'remove', ...
    echo $entry->objectId;  // primary key of the model
    echo $entry->username;  // who made the change
    print_r($entry->getDiffs()); // what changed
}
```

Or through the `Auditor` facade:

```php
use DH\AuditorLaravel\Facades\Auditor;

$entries = Auditor::createQuery(Post::class)->execute();
```

## 🔗 Many-to-Many Relations

Pivot changes are only audited when the relation uses a custom pivot model, with `->using()`:

```php
public function tags(): BelongsToMany
{
    return $this->belongsToMany(Tag::class)->using(PostTagPivot::class);
}
```

```php
use Illuminate\Database\Eloquent\Relations\Pivot;

class PostTagPivot extends Pivot
{
    // no extra code required
}
```

## 🧹 Artisan Commands

```bash
php artisan audit:schema:update                                   # create or update the audit tables
php artisan audit:clean --keep-days=90                            # delete the entries older than 90 days
php artisan audit:clean --entity="App\Models\Post" --keep-days=30 # only the entries of one model
```

## ⚠️ Known Caveats

- **Bulk queries are not audited**: `Model::query()->update([...])` and `Model::query()->delete()` bypass the
  Eloquent model events.
- **Soft deletes**: a soft delete is recorded as a `remove` entry with `"soft_delete": true` in its `extra_data`;
  a restore is recorded as an `update` of `deleted_at`.
- **Doctrine dependency**: `damienharper/auditor` 4.x requires `doctrine/dbal` and `doctrine/orm`, so they are
  installed in any application using this package.

## 🚀 Next Steps

- ⚙️ [Configuration Reference](../configuration/index.md) - All configuration options
- 👁️ [Audit Viewer](../viewer/index.md) - Browse the audit logs in your application
- 🔧 [Customization](../customization/index.md) - User provider, role checker, extra data
