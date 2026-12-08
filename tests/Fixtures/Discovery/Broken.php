<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Discovery;

use DH\Auditor\Attribute\Auditable;
use Missing\BaseModel;

// Its parent class is missing (a dev dependency in production): loading the file fails
#[Auditable]
final class Broken extends BaseModel {}
