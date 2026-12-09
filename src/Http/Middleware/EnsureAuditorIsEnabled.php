<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Http\Middleware;

use DH\Auditor\Auditor;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The viewer and the export answer 404 while auditor is disabled (AUDITOR_ENABLED, or Configuration::disable() at
 * runtime), as in auditor-bundle.
 */
final readonly class EnsureAuditorIsEnabled
{
    public function __construct(private Auditor $auditor) {}

    /**
     * @param \Closure(Request): Response $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        if (!$this->auditor->getConfiguration()->enabled) {
            throw new NotFoundHttpException('Not Found');
        }

        return $next($request);
    }
}
