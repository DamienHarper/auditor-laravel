<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Discovery;

use Illuminate\Database\Eloquent\Model;

final class PlainArticle extends Model
{
    protected $table = 'plain_articles';
}
