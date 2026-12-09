<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Viewer;

use DH\AuditorLaravel\History\HistoryElementInterface;

/**
 * An element of the application, shown as "note:{name}".
 */
final readonly class Note implements \Stringable, HistoryElementInterface
{
    public function __construct(
        public string $name,
        private string $sortKey,
    ) {}

    public function __toString(): string
    {
        return 'note:'.$this->name;
    }

    public function getSortKey(): string
    {
        return $this->sortKey;
    }
}
