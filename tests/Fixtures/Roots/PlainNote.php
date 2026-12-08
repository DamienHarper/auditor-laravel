<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Roots;

use DH\Auditor\Attribute\Auditable;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A note without #[AuditRoot]: its roots come from the configuration.
 */
#[Auditable]
class PlainNote extends Model
{
    protected $table = 'notes';

    protected $fillable = ['body', 'post_id'];

    /**
     * @return BelongsTo<Post, $this>
     */
    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }
}
