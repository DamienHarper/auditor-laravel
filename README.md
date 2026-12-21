# auditor-laravel [![Tweet](https://img.shields.io/twitter/url/http/shields.io.svg?style=social)](https://twitter.com/intent/tweet?text=Create%20audit%20logs%20for%20all%20Eloquent%20model%20changes%20with%20auditor-laravel.&url=https://github.com/DamienHarper/auditor-laravel&hashtags=auditor)

[![Latest Stable Version](https://poser.pugx.org/damienharper/auditor-laravel/v/stable)](https://packagist.org/packages/damienharper/auditor-laravel)
[![Latest Unstable Version](https://poser.pugx.org/damienharper/auditor-laravel/v/unstable)](https://packagist.org/packages/damienharper/auditor-laravel)
[![auditor-laravel 1.x CI](https://github.com/DamienHarper/auditor-laravel/actions/workflows/ci-1.x.yml/badge.svg)](https://github.com/DamienHarper/auditor-laravel/actions/workflows/ci-1.x.yml)
[![codecov](https://codecov.io/gh/DamienHarper/auditor-laravel/branch/main/graph/badge.svg)](https://app.codecov.io/gh/DamienHarper/auditor-laravel/branch/main)
[![License](https://poser.pugx.org/damienharper/auditor-laravel/license)](https://packagist.org/packages/damienharper/auditor-laravel)
[![Total Downloads](https://poser.pugx.org/damienharper/auditor-laravel/downloads)](https://packagist.org/packages/damienharper/auditor-laravel)
[![Monthly Downloads](https://poser.pugx.org/damienharper/auditor-laravel/d/monthly)](https://packagist.org/packages/damienharper/auditor-laravel)
[![Sponsor](https://img.shields.io/badge/sponsor-DamienHarper-ea4aaa?logo=githubsponsors&logoColor=white)](https://github.com/sponsors/DamienHarper)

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

Models under `app/Models` that declare `#[Auditable]` are discovered, and `php artisan migrate` creates their audit
tables (`php artisan audit:schema:update` does it on demand).
See the [installation guide](https://damienharper.github.io/auditor-docs/auditor-laravel/getting-started/installation) and the [quick start](https://damienharper.github.io/auditor-docs/auditor-laravel/getting-started/quick-start)
for the viewer, querying the audit logs and the full configuration.


## Using an AI coding agent?
This package ships an [Agent Skill](https://agentskills.io) in [`skills/auditor-laravel/`](skills/auditor-laravel/SKILL.md)
(`vendor/damienharper/auditor-laravel/skills/` once installed) describing the package. The copy in `vendor/` matches your installed version; the marketplace serves the current major.
With Claude Code:
```
/plugin marketplace add DamienHarper/auditor
/plugin install auditor-laravel@auditor
```
The documentation is also available as [llms.txt](https://damienharper.github.io/auditor-docs/llms.txt).


## Demo
You can try out this package by cloning its companion demo app.
Follow instructions at [auditor-laravel-demo](https://github.com/DamienHarper/auditor-laravel-demo).


## Official Documentation
`auditor-laravel` official documentation can be found [here](https://damienharper.github.io/auditor-docs/auditor-laravel).


## Version Information
| Version | Status                      | Requirements                                 |
|:--------|:----------------------------|:---------------------------------------------|
| 1.x     | Active development :rocket: | PHP >= 8.4, Laravel 13, auditor >= 5.2       |

Changelog is available in the [releases](https://github.com/DamienHarper/auditor-laravel/releases).


## Usage
Once installed and configured, any change to an audited Eloquent model is logged automatically, and
the [viewer](https://damienharper.github.io/auditor-docs/auditor-laravel/viewer), when enabled, shows the history at `/audit`.
Many-to-many changes are only audited through a custom pivot model, and bulk queries
(`Model::query()->update([...])`) are not audited: see the [known caveats](https://damienharper.github.io/auditor-docs/auditor-laravel/getting-started/quick-start#known-caveats).


## Sponsoring

auditor is free and MIT licensed. If you or your company rely on it, [sponsoring its development](https://github.com/sponsors/DamienHarper)
keeps it maintained and up to date with each Symfony, Laravel, Doctrine and PHP release. Organizations can sponsor
from their GitHub account and are billed by GitHub. See the [sponsors of auditor](https://damienharper.github.io/auditor-docs/sponsors).

## Contributing
`auditor-laravel` is an open source project. Contributions made by the community are welcome.
Send us your ideas, code reviews, pull requests and feature requests to help us improve this project.

Do not forget to provide unit tests when contributing to this project.
See [CONTRIBUTING.md](CONTRIBUTING.md) for setup and guidelines.


## Credits
- Thanks to [all contributors](https://github.com/DamienHarper/auditor-laravel/graphs/contributors)


## License
`auditor-laravel` is free to use and is licensed under the [MIT license](http://www.opensource.org/licenses/mit-license.php)
