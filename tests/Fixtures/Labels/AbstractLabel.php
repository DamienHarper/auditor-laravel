<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Labels;

use DH\Auditor\Contract\DiffLabelResolverInterface;

/**
 * A resolver that cannot be built.
 */
abstract class AbstractLabel implements DiffLabelResolverInterface {}
