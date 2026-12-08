# Installation

> **Install auditor-laravel in your Laravel application**

This guide covers the installation of auditor-laravel in a Laravel application.

## 📋 Requirements

| Requirement                           | Version    |
|---------------------------------------|------------|
| PHP                                   | >= 8.4     |
| Laravel                               | 13         |
| auditor                               | >= 5.0     |
| auditor-eloquent-provider             | >= 1.0     |

## 📦 Install via Composer

```bash
composer require damienharper/auditor-laravel
```

> [!IMPORTANT]
> Until their first release, `auditor-laravel` and `auditor-eloquent-provider` are not on Packagist, and Composer does
> not read the repositories declared by a dependency: declare both in the `composer.json` of the application, and
> allow their development versions.
>
> ```json
> {
>     "repositories": [
>         {"type": "vcs", "url": "https://github.com/DamienHarper/auditor-laravel"},
>         {"type": "vcs", "url": "https://github.com/DamienHarper/auditor-eloquent-provider"}
>     ],
>     "minimum-stability": "dev",
>     "prefer-stable": true
> }
> ```

This installs the package along with the `auditor` core library and the Eloquent provider.

## 🔌 Service Provider Registration

### Auto-Discovery (Recommended)

Laravel's package auto-discovery automatically registers `AuditorServiceProvider` and the `Auditor` facade alias. No manual step is required.

### Manual Registration

If auto-discovery is disabled, add the service provider to `bootstrap/providers.php`:

```php
return [
    // ...
    DH\AuditorLaravel\AuditorServiceProvider::class,
];
```

And add the facade alias to `config/app.php`:

```php
'aliases' => [
    // ...
    'Auditor' => DH\AuditorLaravel\Facades\Auditor::class,
],
```

## ⚙️ Publish Configuration

Publish the configuration file to `config/auditor.php`:

```bash
php artisan vendor:publish --tag=auditor-config
```

This minimal default configuration enables auditing. Edit `config/auditor.php` to declare which models to audit:

```php
// config/auditor.php
'entities' => [
    App\Models\User::class => [],
    App\Models\Post::class => [],
],
```

> [!TIP]
> Alternatively, use PHP attributes directly on your Eloquent models — see [Entity Attributes](../configuration/attributes.md).

## 🗄️ Database Schema

Create audit tables by running the built-in Artisan command:

```bash
php artisan audit:schema:update
```

This creates one audit table per auditable entity (e.g. `posts_audit` for the `Post` model).

### Using a Migration (Alternative)

Publish and run the migration stub instead:

```bash
php artisan vendor:publish --tag=auditor-migrations
php artisan migrate
```

> [!NOTE]
> The migration stub calls `audit:schema:update` under the hood. Use this approach when you want schema changes tracked in your migration history.

## 🎨 Publish Views (Optional)

Publish Blade views to customise the built-in viewer:

```bash
php artisan vendor:publish --tag=auditor-views
```

Views are published to `resources/views/vendor/auditor/`.

## ✅ Verification

1. **Mark a model as auditable** using the `#[Auditable]` attribute:
   ```php
   use DH\Auditor\Attribute\Auditable;
   use Illuminate\Database\Eloquent\Model;

   #[Auditable]
   class Post extends Model {}
   ```

2. **Run schema update** to create the `posts_audit` table:
   ```bash
   php artisan audit:schema:update
   ```

3. **Enable the viewer** in `config/auditor.php`:
   ```php
   'viewer' => [
       'enabled' => true,
   ],
   ```

4. **Make a change** to a `Post` record and visit `/audit` to verify it appears in the viewer.

> [!TIP]
> If you don't see the viewer at `/audit`, make sure `viewer.enabled` is `true` and the `web` and `auth` middleware are satisfied.

## 📦 What Gets Installed

The service provider registers these bindings automatically:

| Service                                                             | Purpose                          |
|---------------------------------------------------------------------|----------------------------------|
| `DH\Auditor\Auditor`                                                | Main auditor service             |
| `DH\Auditor\Provider\Eloquent\EloquentProvider`                     | Eloquent provider                |
| `DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader`            | Audit reader                     |
| `DH\AuditorLaravel\User\UserProvider`                               | User info for audit entries      |
| `DH\AuditorLaravel\Security\RoleChecker`                            | Access control for viewer        |

---

## ♻️ Long-Running Queue Workers

When running auditor inside **Laravel Queue workers**, the database connection may be recycled between jobs. Without proper handling, subsequent jobs silently fail because:

- The `EloquentSubscriber` holds stale transaction state from the previous job.
- The `EloquentProvider` reuses cached `PDOStatement` objects bound to a closed connection.

`AuditorServiceProvider` automatically registers a `JobProcessing` listener that calls `EloquentProvider::reset()` before each job. **No additional configuration is required** — this is handled out of the box.

> [!NOTE]
> `reset()` clears the prepared statement cache and any pending transaction buffers accumulated by the previous job.

---

## 🚀 Next Steps

- 🏁 [Quick Start](quick-start.md) - Audit your first model, query the logs
- ⚙️ [Configuration Reference](../configuration/index.md) - All configuration options
- 🏷️ [Entity Attributes](../configuration/attributes.md) - Configure models with PHP attributes
- 👁️ [Audit Viewer](../viewer/index.md) - Using the web interface
- 🔧 [Customization](../customization/index.md) - Custom providers
