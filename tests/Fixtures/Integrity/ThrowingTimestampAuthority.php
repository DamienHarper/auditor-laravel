<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Integrity;

use DH\Auditor\Integrity\Timestamp\Timestamp;
use DH\Auditor\Integrity\Timestamp\TimestampAuthorityInterface;

/**
 * An authority that fails with an error that is not a TimestampException: an unexpected failure.
 */
final class ThrowingTimestampAuthority implements TimestampAuthorityInterface
{
    public function getName(): string
    {
        return 'throwing';
    }

    public function timestamp(string $hash): Timestamp
    {
        throw new \UnexpectedValueException('Unexpected answer.');
    }
}
