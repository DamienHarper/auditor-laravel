# Security Provider

> **Customize how the client IP and the guard are recorded in audit entries**

A security provider returns the client IP and the context name of the change, stored as `ip` and `user_firewall` in
the `blame` column.

## 📝 Interface

```php
namespace DH\Auditor\Security;

interface SecurityProviderInterface
{
    public function __invoke(): array;
}
```

It returns an array with two elements:

```php
return [
    $clientIp,   // string|null - client IP address
    $guardName,  // string|null - guard, or any context name
];
```

## 📦 Built-in Provider

The default `DH\AuditorLaravel\Security\SecurityProvider` reads the current HTTP request:

- the IP comes from `Request::ip()`, so the [trusted proxies](https://laravel.com/docs/requests#configuring-trusted-proxies)
  of the application apply: behind a load balancer, configure them, or every entry gets the IP of the proxy;
- the guard is the default guard at the time of the change: the `auth` middleware makes the guard it authenticated
  with the default one (`auth:sanctum` → `sanctum`), otherwise it is the `defaults.guard` of `config/auth.php`;
- outside an HTTP request (an Artisan command, a queued job, the scheduler), both are `null`. The request that
  Laravel builds for the console has no route: that is how the provider tells it apart.

## 🙈 Anonymizing the IP

With [`anonymize_ip`](../configuration/index.md#anonymize_ip) (`AUDITOR_ANONYMIZE_IP=true`), the IP returned by the
security provider, the built-in one or a custom one, is stored through Symfony's `IpUtils::anonymize()`:
`192.168.1.42` is stored as `192.168.1.0`, and the last 80 bits of an IPv6 are zeroed. A custom provider has nothing
to do for it.

## 🔧 Creating a Custom Provider

```php
<?php

namespace App\Audit;

use DH\Auditor\Security\SecurityProviderInterface;
use Illuminate\Http\Request;

final readonly class CloudflareSecurityProvider implements SecurityProviderInterface
{
    public function __construct(private Request $request) {}

    public function __invoke(): array
    {
        if (null === $this->request->route()) {
            return [null, null];
        }

        return [
            $this->request->header('CF-Connecting-IP') ?? $this->request->ip(),
            'web',
        ];
    }
}
```

Register it in `config/auditor.php`, as a callable or the name of an invokable class resolved from the container:

```php
'security_provider' => App\Audit\CloudflareSecurityProvider::class,
```

---

## 🚀 Next Steps

- 👤 [User Provider](user-provider.md) - Custom user identification
- 🛡️ [Role Checker](role-checker.md) - Custom access control
