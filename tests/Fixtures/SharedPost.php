<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures;

use DH\Auditor\Attribute\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * Another model of the "posts" table: its entries go to the audit table of Post.
 */
#[Auditable]
class SharedPost extends Model
{
    protected $table = 'posts';

    protected $fillable = ['title', 'body'];
}
