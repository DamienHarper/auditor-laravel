<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures;

use DH\Auditor\Attribute\Auditable;

/**
 * A post whose body is a JSON document: its changes are recorded as deep diffs.
 */
#[Auditable]
class JsonPost extends Post
{
    protected $casts = ['body' => 'array'];
}
