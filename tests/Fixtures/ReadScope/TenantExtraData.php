<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\ReadScope;

/**
 * Records the current tenant, read from the "audit_test.tenant" config key, in the extra data of the entries.
 */
final class TenantExtraData
{
    /**
     * @return null|array{tenant: string}
     */
    public function __invoke(): ?array
    {
        $tenant = config('audit_test.tenant');

        return \is_string($tenant) ? ['tenant' => $tenant] : null;
    }
}
