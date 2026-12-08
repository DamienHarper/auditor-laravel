<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Discovery;

use DH\Auditor\Attribute\Auditable;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
abstract class AbstractArticle extends Model {}
