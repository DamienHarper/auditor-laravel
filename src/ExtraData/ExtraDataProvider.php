<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\ExtraData;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * Optional extra_data provider: the name of the route of the current HTTP request, as auditor-bundle's. Opt in with
 * 'extra_data_provider' => ExtraDataProvider::class.
 *
 * Returns null without a named route (a command, a queued job, an unnamed route), so that extra_data stays empty.
 */
final readonly class ExtraDataProvider
{
    /**
     * @return null|array{route: string}
     */
    public function __invoke(): ?array
    {
        // The current container: under Octane, each request has its own
        $container = Container::getInstance();
        $request = $container->bound('request') ? $container->make('request') : null;
        $route = $request instanceof Request ? $request->route() : null;
        $name = $route instanceof Route ? $route->getName() : null;

        return null === $name ? null : ['route' => $name];
    }
}
