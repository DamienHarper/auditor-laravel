---
description: "Audit your first Eloquent model in a Laravel application: mark it, create its audit table, read its history, and handle many-to-many relations."
---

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

Models under `app/Models` are discovered (see the `discover` option). List a model in `config/auditor.php` to set
its options, or when it lives elsewhere:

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
php artisan migrate
```

The audit tables are created or updated after the migrations, also when none was pending: run it again whenever you
audit a new model.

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

To read the history of a model, with the models attached to it, and who changed a field last, see
[Histories](../histories.md); to assert in your tests what was recorded, see [Testing](../testing.md).
When an entry is missing, `php artisan audit:doctor` tells why: see [Troubleshooting](../troubleshooting.md).
What an entry records (operations, diffs, blame, transactions) is described in
[Audit entries](https://damienharper.github.io/auditor-docs/auditor/concepts/entries).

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
php artisan auditor:install                                       # publish the configuration
php artisan audit:schema:update                                   # create or update the audit tables
php artisan auditor:cache                                         # cache the discovered models (run by optimize)
php artisan auditor:clear                                         # remove that cache (run by optimize:clear)
php artisan audit:clean                                           # delete the entries older than 12 months (or the model's max_age)
php artisan audit:clean P90D --include="App\Models\Post"           # keep the last 90 days of one model
php artisan audit:roots:rebuild                                   # index existing entries under their audit roots
php artisan audit:snapshot --all                                  # record the current state of the existing models
php artisan audit:export --format=csv --output=audit.csv          # export the entries (ndjson, json or csv)
```

<a id="known-caveats"></a>

## ⚠️ Known Caveats

- **Bulk queries are not audited by default**: `Model::query()->update([...])`, `insert([...])` and `delete()` bypass the
  Eloquent model events. The [`direct_queries`](../configuration/index.md#direct_queries--direct_queries_max_rows--direct_queries_unsupported--direct_queries_log_channel)
  option reports or audits them.
- **Soft deletes**: a soft delete is recorded as a `remove` entry with `"soft_delete": true` in its `extra_data`;
  a restore is recorded as an `update` of `deleted_at`.

## 🚀 Next Steps

- ⚙️ [Configuration Reference](../configuration/index.md) - All configuration options
- 👁️ [Audit Viewer](../viewer/index.md) - Browse the audit logs in your application
- 🔧 [Customization](../customization/index.md) - User provider, role checker, extra data
