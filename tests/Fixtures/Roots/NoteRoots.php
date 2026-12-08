<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Roots;

use DH\AuditorLaravel\Tests\Fixtures\Post;
use Illuminate\Database\Eloquent\Model;

/**
 * Root resolver: a note belongs to the history of the post whose title is its body.
 */
final class NoteRoots
{
    /**
     * @return array<string, ?Post>
     */
    public function __invoke(Model $model): array
    {
        return $model instanceof PlainNote ? ['topic' => Post::query()->where('title', $model->body)->first()] : [];
    }
}
