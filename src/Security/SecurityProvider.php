<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Security;

use DH\Auditor\Security\SecurityProviderInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;

/**
 * The client IP and the guard of the current HTTP request, as [ip, guard], stored as "ip" and "user_firewall" in the
 * blame. The IP is read through Request::ip(), so the trusted proxies of the application apply; the guard is recorded
 * only when it authenticated a user. Outside an HTTP request (a command, a queued job), both are null: an application
 * running in the console serves no HTTP request, except in tests, where the requests have a route and the request
 * that Laravel builds for the console has none.
 */
final readonly class SecurityProvider implements SecurityProviderInterface
{
    /**
     * @return array{0: null|string, 1: null|string}
     */
    public function __invoke(): array
    {
        // The current container: under Octane, each request has its own
        $app = Container::getInstance();
        $request = $app->bound('request') ? $app->make('request') : null;

        if (!$request instanceof Request || !$this->servesHttpRequest($app, $request)) {
            return [null, null];
        }

        // The auth middleware makes the guard it authenticated with the default one (Auth::shouldUse())
        $auth = $app->make('auth');
        $guard = $auth->getDefaultDriver();

        return [$request->ip(), \is_string($guard) && $auth->guard($guard)->check() ? $guard : null];
    }

    private function servesHttpRequest(Container $app, Request $request): bool
    {
        // Before routing (a global middleware), the request has no route yet
        return ($app instanceof Application && !$app->runningInConsole()) || null !== $request->route();
    }
}
