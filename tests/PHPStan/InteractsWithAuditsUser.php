<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\PHPStan;

use DH\AuditorLaravel\Testing\InteractsWithAudits;

/**
 * A user of the InteractsWithAudits trait, for PHPStan: it only analyses a trait in the classes that use it, and does
 * not analyse the tests.
 *
 * @internal
 */
final class InteractsWithAuditsUser
{
    use InteractsWithAudits;
}
