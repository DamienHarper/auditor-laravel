<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Security;

use DH\Auditor\Security\SecurityProviderInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;

/**
 * The client IP and the guard of the current HTTP request, as [ip, guard], stored as "ip" and "user_firewall" in the
 * blame. The IP is read through Request::ip(), so the trusted proxies of the application apply. Outside an HTTP request
 * (a command, a queued job), both are null: the request that Laravel builds for the console has no route.
 */
final readonly class SecurityProvider implements SecurityProviderInterface
{
    public function __construct(private Container $container) {}

    /**
     * @return array{0: null|string, 1: null|string}
     */
    public function __invoke(): array
    {
        $request = $this->container->bound('request') ? $this->container->make('request') : null;

        if (!$request instanceof Request || null === $request->route()) {
            return [null, null];
        }

        // The auth middleware makes the guard it authenticated with the default one (Auth::shouldUse())
        $guard = $this->container->make('auth')->getDefaultDriver();

        return [$request->ip(), \is_string($guard) ? $guard : null];
    }
}
