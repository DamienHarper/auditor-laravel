<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\History;

/**
 * Sort keys that compare with Entry::getSortKey(): an element of the application dated like an audit entry sorts
 * next to it.
 */
final class SortKey
{
    private function __construct() {}

    /**
     * Sort key of an element dated $at; $discriminator orders elements of the same microsecond (an id, a class…).
     */
    public static function of(\DateTimeInterface $at, string $discriminator = ''): string
    {
        $utc = \DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone('UTC'));

        return \sprintf('%s %s', $utc->format('Y-m-d\TH:i:s.u'), $discriminator);
    }
}
