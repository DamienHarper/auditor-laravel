<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Diagnostic;

use Illuminate\Database\Eloquent\Model;

/**
 * Not audited.
 */
final class Tag extends Model
{
    public $timestamps = false;

    protected $table = 'tags';

    protected $guarded = [];
}
