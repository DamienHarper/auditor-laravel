<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures;

/**
 * An invokable class named in a callable option of the configuration.
 */
final class InvokableFixture
{
    public function __invoke(): null
    {
        return null;
    }
}
