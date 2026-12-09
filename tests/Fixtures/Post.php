<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures;

use DH\Auditor\Attribute\Auditable;
use DH\AuditorLaravel\Concerns\HasAuditHistory;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
class Post extends Model
{
    use HasAuditHistory;

    protected $table = 'posts';

    protected $fillable = ['title', 'body'];
}
