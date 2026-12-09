<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\History;

use DH\Auditor\History\Change;
use DH\Auditor\History\HistoryItem;
use DH\AuditorLaravel\Attribute\AsChangeDescriber;
use DH\AuditorLaravel\History\ChangeDescriberInterface;
use DH\AuditorLaravel\History\Phrase;

#[AsChangeDescriber(entity: Post::class, field: 'title')]
final class PostTitleDescriber implements ChangeDescriberInterface
{
    public function describe(Change $change, HistoryItem $item): Phrase
    {
        return Phrase::of('retitled the post');
    }
}
