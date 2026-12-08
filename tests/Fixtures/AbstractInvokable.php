<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures;

/**
 * An invokable class that the container cannot build.
 */
abstract class AbstractInvokable
{
    public function __invoke(): null
    {
        return null;
    }
}
