<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\ReadScope;

use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\JsonFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;

/**
 * Keeps the entries of the current tenant, recorded in their extra data by TenantExtraData; strict, so that it fails
 * rather than fall back to LIKE patterns.
 */
final class TenantScope
{
    public function __invoke(Query $query): void
    {
        $query->addFilter(new JsonFilter('extra_data', 'tenant', (string) config('audit_test.tenant'), strict: true));
    }
}
