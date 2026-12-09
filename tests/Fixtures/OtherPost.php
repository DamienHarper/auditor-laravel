<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures;

use DH\Auditor\Attribute\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * A "posts" table of another connection: its entries go to the same audit table as Post's.
 */
#[Auditable]
class OtherPost extends Model
{
    protected $connection = 'other';

    protected $table = 'posts';

    protected $fillable = ['title', 'body'];
}
