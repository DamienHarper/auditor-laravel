<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Diagnostic;

use DH\Auditor\Attribute\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Its changes touch its article.
 */
#[Auditable]
final class Remark extends Model
{
    protected $table = 'remarks';

    protected $guarded = [];

    protected $touches = ['article'];

    /**
     * @return BelongsTo<Article, $this>
     */
    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }
}
