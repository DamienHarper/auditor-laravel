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
    App\Models\User::class => [],   // declares the entity is auditable
    App\Models\Post::class => [],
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

## ⚠️ Model Not in Config

> [!CAUTION]
> If a model has `#[Auditable]` but is **not** listed in `config/auditor.php` `entities`, it **will not** be audited.

```php
// config/auditor.php — User is NOT listed
'entities' => [
    App\Models\Post::class => [],
],
```

```php
// This model will NOT be audited (not declared in config)
#[Auditable]
class User extends Model {}
```

Either:
- ✅ Add to config: `App\Models\User::class => []`
- ✅ Or rely on config-only declaration (no attribute required)

---

## 🚀 Next Steps

- ⚙️ [Configuration Reference](index.md) - All config options
- 🗄️ [Storage Configuration](storage.md) - Multi-database setup
- 🛡️ [Role Checker](../customization/role-checker.md) - Custom access control
