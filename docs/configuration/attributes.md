# Entity Attributes

> **Configure auditing with PHP 8 attributes**

PHP attributes provide an alternative to the `entities` array in `config/auditor.php` for declaring auditable models.

> [!NOTE]
> Attributes and config-array declarations can be combined. See [Combining with Config](#-combining-with-config) below.

## 📋 Available Attributes

| Attribute      | Target   | Description                                      |
|----------------|----------|--------------------------------------------------|
| `#[Auditable]` | Class    | Marks an Eloquent model as auditable             |
| `#[Ignore]`    | Property | Excludes a property from auditing                |
| `#[Security]`  | Class    | Defines Gate abilities required to view audits   |
| `#[Mask]`      | Class or property | Records the change of a field without its values |
| `#[DiffLabel]` | Class or property | Stores a readable label next to the values of a field |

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

## 🚫 #[Ignore]

Excludes a model property from being audited.

```php
<?php

namespace App\Models;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Ignore;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
class User extends Model
{
    protected $fillable = ['name', 'email', 'password'];

    #[Ignore]
    protected string $password;     // Not audited

    #[Ignore]
    protected ?string $rememberToken; // Not audited
}
```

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

    #[Ignore]
    protected string $password;

    #[Ignore]
    protected ?string $rememberToken;

    #[Ignore]
    protected ?\DateTimeInterface $lastLoginAt;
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
class User extends Model
{
    #[Ignore]
    protected string $password;

    // created_at and updated_at are automatically ignored via config
}
```

### 📊 Precedence Rules

```mermaid
flowchart TD
    A["Attribute #[Auditable]"] -->|overrides| B["config entities.*.enabled"]
    C["Attribute #[Ignore]"] -->|adds to| D["config ignored_columns"]
    E["Attribute #[Security]"] -->|overrides| F["config entities.*.roles"]
```

| Attribute       | Behaviour                                            |
|-----------------|------------------------------------------------------|
| `#[Auditable]`  | Overrides `entities.*.enabled` from config           |
| `#[Ignore]`     | Combines with `ignored_columns` (config + attribute) |
| `#[Security]`   | Overrides `entities.*.roles` from config             |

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
