# auditor-laravel [![Tweet](https://img.shields.io/twitter/url/http/shields.io.svg?style=social)](https://twitter.com/intent/tweet?text=Create%20audit%20logs%20for%20all%20Eloquent%20model%20changes%20with%20auditor-laravel.&url=https://github.com/DamienHarper/auditor-laravel&hashtags=auditor)

[![Latest Stable Version](https://poser.pugx.org/damienharper/auditor-laravel/v/stable)](https://packagist.org/packages/damienharper/auditor-laravel)
[![Latest Unstable Version](https://poser.pugx.org/damienharper/auditor-laravel/v/unstable)](https://packagist.org/packages/damienharper/auditor-laravel)
[![auditor-laravel 1.x CI](https://github.com/DamienHarper/auditor-laravel/actions/workflows/ci-1.x.yml/badge.svg)](https://github.com/DamienHarper/auditor-laravel/actions/workflows/ci-1.x.yml)
[![codecov](https://codecov.io/gh/DamienHarper/auditor-laravel/branch/main/graph/badge.svg)](https://app.codecov.io/gh/DamienHarper/auditor-laravel/branch/main)
[![License](https://poser.pugx.org/damienharper/auditor-laravel/license)](https://packagist.org/packages/damienharper/auditor-laravel)
[![Total Downloads](https://poser.pugx.org/damienharper/auditor-laravel/downloads)](https://packagist.org/packages/damienharper/auditor-laravel)
[![Monthly Downloads](https://poser.pugx.org/damienharper/auditor-laravel/d/monthly)](https://packagist.org/packages/damienharper/auditor-laravel)

`auditor-laravel` integrates the [`auditor`](https://github.com/DamienHarper/auditor) library into Laravel applications.

It records every insert, update, removal and many-to-many change of your Eloquent models in
audit tables, with who made the change, when and how, and ships a web viewer to browse the history.
It pulls in [`auditor`](https://github.com/DamienHarper/auditor) (the core) and
[`auditor-eloquent-provider`](https://github.com/DamienHarper/auditor-eloquent-provider) (the Eloquent ORM provider).


## Quick start
```bash
composer require damienharper/auditor-laravel
php artisan vendor:publish --tag=auditor-config
```

```php
use DH\Auditor\Attribute\Auditable;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
class Post extends Model
{
}
```

Then create the audit tables (`php artisan audit:schema:update`, or publish the migration stub with
`php artisan vendor:publish --tag=auditor-migrations` and run `php artisan migrate`).
See the [installation guide](docs/getting-started/installation.md) and the [quick start](docs/getting-started/quick-start.md)
for the viewer, querying the audit logs and the full configuration.


## Official Documentation
`auditor-laravel` documentation can be found in the [docs/](docs/) folder.


## Version Information
| Version | Status                      | Requirements                                 |
|:--------|:----------------------------|:---------------------------------------------|
| 1.x     | Active development :rocket: | PHP >= 8.4, Laravel 11 or 12, auditor >= 4.2 |

> [!WARNING]
> `auditor-eloquent-provider` now requires `auditor` 5, which only Laravel 13 can install: until
> `auditor-laravel` is ported to `auditor` 5 and Laravel 13, it cannot be installed with the current provider.

Changelog is available in the [releases](https://github.com/DamienHarper/auditor-laravel/releases).


## Usage
Once installed and configured, any change to an audited Eloquent model is logged automatically, and
the [viewer](docs/viewer/index.md), when enabled, shows the history at `/audit`.
Many-to-many changes are only audited through a custom pivot model, and bulk queries
(`Model::query()->update([...])`) are not audited: see the [known caveats](docs/getting-started/quick-start.md#known-caveats).


## Contributing
`auditor-laravel` is an open source project. Contributions made by the community are welcome.
Send us your ideas, code reviews, pull requests and feature requests to help us improve this project.

Do not forget to provide unit tests when contributing to this project.
See [CONTRIBUTING.md](CONTRIBUTING.md) for setup and guidelines.


## Credits
- Thanks to [all contributors](https://github.com/DamienHarper/auditor-laravel/graphs/contributors)


## License
`auditor-laravel` is free to use and is licensed under the [MIT license](http://www.opensource.org/licenses/mit-license.php)
