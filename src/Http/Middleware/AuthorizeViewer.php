<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Http\Middleware;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global access to the audit viewer: when the application defines the "viewAudit" ability, the viewer answers 403 to
 * whom it denies (a guest included, unless the ability accepts a null user). Without it, the "middleware" option
 * (auth by default) and the roles of the models decide.
 */
final readonly class AuthorizeViewer
{
    public const string ABILITY = 'viewAudit';

    public function __construct(private Gate $gate) {}

    /**
     * @param \Closure(Request): Response $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        if ($this->gate->has(self::ABILITY)) {
            $this->gate->authorize(self::ABILITY);
        }

        return $next($request);
    }
}
