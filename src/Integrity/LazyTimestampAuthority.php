<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Integrity;

use DH\Auditor\Exception\TimestampException;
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
     * @param string                                  $label   names the authority in the error when it cannot be built
     */
    public function __construct(private readonly \Closure $factory, private readonly string $label) {}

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
     *
     * @throws TimestampException when it cannot be built: as an authority that fails, it does not stop the others
     */
    public function authority(): TimestampAuthorityInterface
    {
        try {
            return $this->authority ??= ($this->factory)();
        } catch (\Throwable $throwable) {
            throw new TimestampException(\sprintf('The timestamp authority "%s" could not be built: %s', $this->label, $throwable->getMessage()), 0, $throwable);
        }
    }
}
