<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Diagnostic;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Ignore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An audited model with a column and a relation left out, and a relation whose changes cannot be audited.
 */
#[Auditable]
#[Ignore(field: 'views')]
#[Ignore(field: 'hiddenTags')]
final class Article extends Model
{
    use SoftDeletes;

    protected $table = 'articles';

    protected $guarded = [];

    /**
     * @return BelongsToMany<Tag, $this, ArticleTag>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'article_tag')->using(ArticleTag::class)->withPivot('position');
    }

    /**
     * @return BelongsToMany<Tag, $this>
     */
    public function plainTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'article_plain_tag');
    }

    /**
     * @return BelongsToMany<Tag, $this>
     */
    public function hiddenTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'article_plain_tag');
    }
}
