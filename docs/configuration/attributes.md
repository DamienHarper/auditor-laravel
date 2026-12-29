---
description: "Declare the audited models of a Laravel application with #[Auditable], #[Ignore], #[Security], #[Mask], #[DiffLabel] and #[AuditRoot], found by discovery."
---

# Entity Attributes

> **Configure auditing with PHP 8 attributes**

PHP attributes provide an alternative to the `entities` array in `config/auditor.php` for declaring auditable models.

> [!NOTE]
> Attributes and config-array declarations can be combined. See [Combining with Config](#-combining-with-config) below.

## 📋 Available Attributes

| Attribute      | Target   | Description                                      |
|----------------|----------|--------------------------------------------------|
| `#[Auditable]` | Class    | Marks an Eloquent model as auditable             |
| `#[Ignore]`    | Class or property | Excludes a field from auditing          |
| `#[Security]`  | Class    | Defines Gate abilities required to view audits   |
| `#[Mask]`      | Class or property | Records the change of a field without its values |
| `#[DiffLabel]` | Class or property | Stores a readable label next to the values of a field |
| `#[AuditRoot]` | Class    | Indexes the entries of the model under a root model |

All attributes are in the `DH\Auditor\Attribute` namespace.

## 🏷️ #[Auditable]

Marks an Eloquent model class for auditing.

### Basic Usage

```php
<?php

namespace App\Models;

use DH\Auditor\Attribute\Auditable;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
class Post extends Model
{
    protected $fillable = ['title', 'body'];
}
```

Once marked, every `created`, `updated`, and `deleted` Eloquent event on this model is captured as an audit entry.

### Disabled by Default

Create an audit table but do not log changes until auditing is enabled at runtime:

```php
#[Auditable(enabled: false)]
class Post extends Model
{
    // Auditing is OFF by default
    // Can be enabled at runtime via the Auditor service
}
```

### Retention Policy

`maxAge` (an ISO 8601 duration) and `maxEntries` (a positive integer) set the retention policy of the model, applied by
`audit:clean` (see [Retention](../maintenance/retention.md)):

```php
#[Auditable(maxAge: 'P2Y', maxEntries: 10000)]
class Payment extends Model {}
```

The `max_age` and `max_entries` options of the model in `entities` override them key by key (`'max_age' => null`
disables the attribute value). An invalid value throws when the attribute is read (at the first change of the model,
or by `audit:clean`), while an invalid option throws when the configuration is loaded.

### Direct Queries

`directQueries` tells what to do with the `INSERT`, `UPDATE` and `DELETE` queries that change the model without
its events (`Post::query()->update([…])`, raw SQL, `saveQuietly()`): `'ignore'`, `'warn'` or `'audit'`, whatever
[`direct_queries`](index.md#direct_queries--direct_queries_max_rows--direct_queries_unsupported--direct_queries_log_channel)
says:

```php
#[Auditable(directQueries: 'audit')]
class Price extends Model {}
```

The `direct_queries` option of the model in `entities` overrides it.

## 🚫 #[Ignore]

Excludes a field from the audit: its changes are not recorded. Eloquent attributes are not PHP properties: put the
attribute on the class and name the field, as the column is named (it is repeatable).

```php
<?php

namespace App\Models;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Ignore;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
#[Ignore(field: 'password')]         // Not audited
#[Ignore(field: 'remember_token')]   // Not audited
class User extends Model
{
    protected $fillable = ['name', 'email', 'password'];
}
```

> [!WARNING]
> `#[Ignore]` also works on a property, whose name is then the field (`$remember_token`, not `$rememberToken`), but do
> not declare properties for the attributes of an Eloquent model: inside the class, `$this->password` would read and
> write the PHP property instead of the attribute of the model.

> [!TIP]
> Columns listed in the global `ignored_columns` configuration don't need `#[Ignore]`.

## 🔒 #[Security]

Restricts access to view audit logs based on Laravel Gate abilities.

```php
<?php

namespace App\Models;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Security;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
#[Security(view: ['admin'])]
class User extends Model
{
    // Only users passing Gate::allows('admin') can view User audits
}
```

### Multiple Abilities (OR Logic)

```php
#[Security(view: ['admin', 'auditor'])]
class User extends Model
{
    // Users passing Gate::allows('admin') OR Gate::allows('auditor') can view
}
```

> [!TIP]
> The Gate ability names here correspond to the strings you pass to `Gate::define()` or policies in your Laravel application.

## 🙈 #[Mask]

Records that a field changed without storing its values. Eloquent models seldom declare a property per column: put
the attribute on the class and name the field (it is repeatable).
[Masking sensitive fields](https://damienharper.github.io/auditor-docs/auditor/concepts/masking) explains the strategies and their limits.

```php
<?php

namespace App\Models;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Mask;
use DH\Auditor\Masking\MaskStrategy;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
#[Mask(field: 'password')]                                  // stored as "***"
#[Mask(field: 'email', strategy: MaskStrategy::KeyedHash)]   // stored as an HMAC-SHA256
class User extends Model {}
```

`MaskStrategy::KeyedHash` is keyed with the [`mask_secret`](index.md#mask_secret) option (`AUDITOR_MASK_SECRET`):
equal values give equal hashes, so the entries of one value can be found without storing it. A `KeyedHash` mask
without a secret throws an `InvalidArgumentException` at the first change of an audited model, before anything is
written.

## 🏷️ #[DiffLabel]

Stores a readable label next to the values of a field (`{"value": 2, "label": "Electronics"}`), given by a resolver
implementing `DH\Auditor\Contract\DiffLabelResolverInterface`. Put it on the class and name the field (it is
repeatable):

```php
use App\Audit\CategoryLabel;
use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\DiffLabel;

#[Auditable]
#[DiffLabel(resolver: CategoryLabel::class, field: 'category_id')]
class Product extends Model {}
```

The resolver is built by the Laravel container, without registration. A property-level `#[DiffLabel]` (without
`field`) wins over a class-level one for the same field, and the attributes of a class win over the ones it inherits.
See [Diff Label Resolvers](../customization/diff-label-resolvers.md).

## 🌳 #[AuditRoot]

Indexes the entries of the model under a root model, so that the history of the root also holds the changes made to
its satellites (the comments of a post, the lines of an order…).

```php
use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\AuditRoot;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Auditable]
#[AuditRoot('post')]          // the post of the comment
#[AuditRoot('post.author')]   // and the author of that post
class Comment extends Model
{
    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }
}
```

- The path is a chain of single-valued relation methods (`belongsTo`, `hasOne`, `morphOne`, `morphTo`,
  `hasOneThrough`); a collection relation throws an `InvalidArgumentException`. A path whose value is null is skipped.
- The roots are resolved when the change is recorded (before the row is deleted, for a removal). A relation that is
  not loaded is queried without the global scopes of the related model, and `Model::preventLazyLoading()` does not get
  in the way.
- The `roots` model option sets paths without attributes (`'roots' => ['post']`), added to those of the attributes.
  For a root that no path reaches, see [`root_resolver`](index.md#root_resolver).
- The index table (`audit_root`, with the `table_prefix`) is created by `audit:schema:update`, and after `migrate`
  (see [`update_schema_on_migrate`](index.md#update_schema_on_migrate)).
- After adding a root to a model whose entries already exist, `php artisan audit:roots:rebuild` indexes them (see
  [Rebuilding the index](#rebuilding-the-index)). When `audit:clean` cleans an audit table, it also deletes the index
  rows of that table whose entry is gone (rows written by hand included). The rows of an audit table that is no longer
  audited are left: delete them yourself.

### Rebuilding the index

```bash
php artisan audit:roots:rebuild                                          # every model with root paths
php artisan audit:roots:rebuild --entity="App\Models\Comment" --dry-run  # count the missing rows of one model
```

The diffs are replayed: a path is followed through the audit history of the models it goes through, as they were when
each entry was written. Only `belongsTo` and `morphTo` relations can be replayed (their foreign key is a column of the
model), through audited models whose foreign keys are neither ignored nor masked. Only missing rows are written and no
row is ever deleted, so the command can be run again safely; rows of a `root_resolver` (which cannot be replayed) or
written by hand are kept. Legacy entries (schema v1) are not indexed. The command fails when an `--entity` is not audited, or when the diffs
of an entry cannot be read; with `--isolated`, a run started while another one runs fails without doing anything.

## 📝 Complete Example

```php
<?php

namespace App\Models;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Ignore;
use DH\Auditor\Attribute\Security;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Auditable]
#[Security(view: ['admin', 'auditor'])]
#[Ignore(field: 'password')]
#[Ignore(field: 'remember_token')]
#[Ignore(field: 'last_login_at')]
class User extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];
}
```

## 🔀 Combining with Config

You can use both attributes and the `entities` array in `config/auditor.php`:

```php
// config/auditor.php
'ignored_columns' => [
    'created_at',
    'updated_at',
],

'entities' => [
    App\Models\Post::class => [],   // needed only outside the discover directories
],
```

```php
// Entity uses attributes for fine-grained control
#[Auditable]
#[Security(view: ['admin'])]
#[Ignore(field: 'password')]
class User extends Model
{
    // created_at and updated_at are automatically ignored via config
}
```

### 📊 Precedence Rules

The options of a model in `entities` win over its attributes, option by option; lists are combined:

```mermaid
flowchart TD
    B["config entities.*.enabled"] -->|overrides| A["Attribute #[Auditable]"]
    E["config entities.*.roles"] -->|overrides| F["Attribute #[Security]"]
    C["Attribute #[Ignore]"] -->|adds to| D["config ignored_columns"]
```

| Attribute       | Behaviour                                                                    |
|-----------------|------------------------------------------------------------------------------|
| `#[Auditable]`  | `entities.*.enabled` overrides `enabled`; `max_age` / `max_entries` override `maxAge` / `maxEntries` key by key |
| `#[Security]`   | `entities.*.roles` overrides it                                              |
| `#[Ignore]`     | Combines with `ignored_columns` (config + attribute)                         |
| `#[Mask]`, `#[DiffLabel]` | Merged field by field with `masks` / `diff_label_resolvers` (the config wins for a field) |
| `#[AuditRoot]`  | Combines with `roots`                                                        |

## 🔎 Discovery

Models that declare `#[Auditable]` in the directories of the [`discover`](index.md#discover) option (`app/Models` by
default) are audited without being listed in `entities`. A model outside those directories must be listed:

```php
// config/auditor.php
'entities' => [
    Modules\Billing\Invoice::class => [],
],
```

---

## 🚀 Next Steps

- ⚙️ [Configuration Reference](index.md) - All config options
- 🗄️ [Storage Configuration](storage.md) - Multi-database setup
- 🛡️ [Role Checker](../customization/role-checker.md) - Custom access control
