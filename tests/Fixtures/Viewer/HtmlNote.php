<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Viewer;

use DH\AuditorLaravel\History\HistoryElementInterface;
use Illuminate\Contracts\Support\Htmlable;

/**
 * An element of the application that renders its own HTML.
 */
final readonly class HtmlNote implements HistoryElementInterface, Htmlable
{
    public function __construct(
        public string $html,
        private string $sortKey,
    ) {}

    public function toHtml(): string
    {
        return $this->html;
    }

    public function getSortKey(): string
    {
        return $this->sortKey;
    }
}
