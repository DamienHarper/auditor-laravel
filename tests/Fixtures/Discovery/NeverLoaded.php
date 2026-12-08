<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Discovery;

use Illuminate\Database\Eloquent\Model;

// Without the attribute, discovery must not load this class (nothing else uses it)
final class NeverLoaded extends Model {}
