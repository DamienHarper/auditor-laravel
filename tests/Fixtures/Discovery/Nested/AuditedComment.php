<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Discovery\Nested;

use DH\Auditor\Attribute\Auditable;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
final class AuditedComment extends Model
{
    protected $table = 'comments';

    protected $fillable = ['body'];
}
