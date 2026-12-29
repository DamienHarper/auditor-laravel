<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Diagnostic;

use Illuminate\Database\Eloquent\Relations\Pivot;

final class ArticleTag extends Pivot
{
    public $timestamps = false;

    protected $table = 'article_tag';
}
