<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Integrity;

use DH\Auditor\Integrity\Timestamp\Timestamp;
use DH\Auditor\Integrity\Timestamp\TimestampAuthorityInterface;
use DH\AuditorLaravel\Tests\Integrity\LazyTimestampAuthorityTest;

/**
 * A timestamp authority of "auditor.integrity.timestamp.authorities", built at its first use: the provider is built on
 * every request and every command, the authorities (and their HTTP clients) only serve the seals.
 *
 * @see LazyTimestampAuthorityTest
 *
 * @internal
 */
final class LazyTimestampAuthority implements TimestampAuthorityInterface
{
    private ?TimestampAuthorityInterface $authority = null;

    /**
     * @param \Closure(): TimestampAuthorityInterface $factory
     */
    public function __construct(private readonly \Closure $factory) {}

    public function getName(): string
    {
        return $this->authority()->getName();
    }

    public function timestamp(string $hash): Timestamp
    {
        return $this->authority()->timestamp($hash);
    }

    /**
     * The authority, built once.
     */
    public function authority(): TimestampAuthorityInterface
    {
        return $this->authority ??= ($this->factory)();
    }
}
