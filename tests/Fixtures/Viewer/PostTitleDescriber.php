<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Viewer;

use DH\Auditor\History\Change;
use DH\Auditor\History\HistoryItem;
use DH\AuditorLaravel\Attribute\AsChangeDescriber;
use DH\AuditorLaravel\History\ChangeDescriberInterface;
use DH\AuditorLaravel\History\Phrase;
use DH\AuditorLaravel\Tests\Fixtures\Post;

#[AsChangeDescriber(entity: Post::class, field: 'title')]
#[AsChangeDescriber(entity: Post::class)]
final class PostTitleDescriber implements ChangeDescriberInterface
{
    public function describe(Change $change, HistoryItem $item): Phrase
    {
        return Phrase::of(null === $change->field ? 'touched the post' : 'retitled the post');
    }
}
