<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\History;

use Illuminate\Database\Eloquent\Model;

/**
 * A model of the history tests, never stored: only its fillable attributes (their order) and its casts are read.
 * status (enum, translatable), kind (enum), priority (int enum), startsAt (no cast: Eloquent has no time cast),
 * featured (boolean), publishedAt (datetime), deadline (date), body and title (no cast).
 */
final class Post extends Model
{
    protected $fillable = ['title', 'body', 'status', 'kind', 'priority', 'startsAt', 'featured', 'publishedAt', 'deadline'];

    protected function casts(): array
    {
        return [
            'status' => PostStatus::class,
            'kind' => PostKind::class,
            'priority' => PostPriority::class,
            'featured' => 'boolean',
            'publishedAt' => 'immutable_datetime',
            'deadline' => 'immutable_date',
        ];
    }
}
