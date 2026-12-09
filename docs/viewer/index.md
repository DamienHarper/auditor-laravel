# Audit Viewer

> **Web interface for browsing audit logs**

The package includes a Blade-based web interface for browsing audit logs.

## ✨ Enabling the Viewer

```php
// config/auditor.php
'viewer' => [
    'enabled' => true,
],
```

Or with all options:

```php
'viewer' => [
    'enabled'    => true,
    'page_size'  => 50,
    'middleware' => ['web', 'auth'],
    'prefix'     => 'audit',
],
```

## 🛤️ Routes

The viewer registers two routes when enabled:

| Route name       | URL               | Description                       |
|------------------|-------------------|-----------------------------------|
| `auditor.index`  | `/audit`          | List all audited models           |
| `auditor.show`   | `/audit/{entity}` | Audit history for a specific model|

The URL prefix is configurable via `viewer.prefix`. The default is `audit`, resulting in `/audit`.

## 📄 Pages

### Entity List (`/audit`)

Displays all auditable models with:
- 📋 Model class name (FQCN)
- 🗄️ Audit table name
- 🔗 Link to view history

### Audit History (`/audit/{entity}`)

Shows audit entries for a model:
- 📅 Chronological list (newest first)
- 🏷️ Operation type badge (insert / update / remove / associate / dissociate)
- 👤 User identifier and timestamp
- 📝 Changed columns (diff), expandable via `<details>`

The `{entity}` parameter encodes the model FQCN with backslashes replaced by hyphens:

```
App\Models\User → App-Models-User
```

So audits for `App\Models\User` are at:
```
/audit/App-Models-User
```

## 🔒 Access Control

### Via Middleware

Apply middleware to all viewer routes using the `viewer.middleware` config:

```php
'viewer' => [
    'middleware' => ['web', 'auth', 'can:view-audits'],
],
```

This is the recommended approach for global access control.

### Via Entity Roles (Gate Abilities)

Restrict access per model using the `roles` option in config:

```php
// config/auditor.php
'entities' => [
    App\Models\User::class => [
        'roles' => [
            'view' => ['admin', 'auditor'],
        ],
    ],
    App\Models\Post::class => [
        'roles' => [
            'view' => ['editor'],
        ],
    ],
    App\Models\Comment::class => [],  // No restrictions
],
```

### Via Attributes

```php
use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Security;

#[Auditable]
#[Security(view: ['admin'])]
class User extends Model {}
```

### Via Laravel Route Middleware

You can also protect the entire `/audit` prefix via `routes/web.php` or `bootstrap/app.php`:

```php
// bootstrap/app.php (Laravel 11+)
->withMiddleware(function (Middleware $middleware) {
    $middleware->redirectGuestsTo('/login');
})
```

Or in a route group:

```php
Route::middleware(['auth', 'can:view-audits'])->prefix('audit')->group(function () {
    // The package registers its own routes; this just adds an extra layer
});
```

> [!TIP]
> The simplest approach is to use `viewer.middleware`. Reserve per-entity `roles` for finer-grained control within an already-authenticated area.

### Restricting the Entries (Read Scope)

Roles decide whether a model's history can be viewed at all. To restrict which entries are shown, for instance those
of the current tenant, set the [`read_scope`](../configuration/index.md#read_scope) option: the viewer reads through
it, as the `Auditor` facade and the `Reader` do, and the counts and pages only cover the entries in the scope.

## 🔗 URL Format

Model namespaces use hyphens instead of backslashes in URLs:

```
App\Models\User → App-Models-User
```

This conversion is applied automatically by the viewer. When generating links manually:

```php
$entity = str_replace('\\', '-', App\Models\User::class);
// → 'App-Models-User'

route('auditor.show', ['entity' => $entity]);
```

## 🎨 Customizing Views

Publish the Blade views to override them:

```bash
php artisan vendor:publish --tag=auditor-views
```

Views are published to `resources/views/vendor/auditor/`:

```
resources/views/vendor/auditor/
├── layout.blade.php      # Master layout
├── index.blade.php       # Entity list
└── show.blade.php        # Audit history
```

### Custom Layout

Override `layout.blade.php` to integrate the viewer into your application's design:

```blade
{{-- resources/views/vendor/auditor/layout.blade.php --}}
@extends('layouts.app')

@section('content')
    @yield('auditor_content')
@endsection
```

> [!NOTE]
> The default layout is a standalone HTML page with minimal styling. It works out of the box without any CSS framework.

## 🚫 Disabling the Viewer

```php
'viewer' => [
    'enabled' => false,
],
```

When disabled, the viewer routes are not registered and `/audit` returns 404.

---

## 🚀 Next Steps

- 🛡️ [Role Checker](../customization/role-checker.md) - Per-entity access control
- ⚙️ [Configuration](../configuration/index.md) - All viewer options
