<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Discovery;

use DH\Auditor\Attribute\Auditable;

#[Auditable]
final class NotAModel {}
