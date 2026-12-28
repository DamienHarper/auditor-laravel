<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Mcp;

use DH\Auditor\History\HistoryItem;
use DH\Auditor\Mcp\Options;
use DH\Auditor\Mcp\Output\HistoryDescriberInterface;
use DH\AuditorLaravel\History\HistoryPhraser;

/**
 * Tells an action of the MCP tool results with the phrases of the viewer: translated, with the field labels and the
 * change describers of the application, as the PhraserHistoryDescriber of auditor-bundle.
 *
 * "2026-12-01 10:00:00 UTC · alice · changed Title from “Hello” to “Hello world”"
 */
final readonly class PhraserHistoryDescriber implements HistoryDescriberInterface
{
    public function __construct(
        private HistoryPhraser $phraser,
        private Options $options,
    ) {}

    public function describe(HistoryItem $item): string
    {
        return \sprintf('%s · %s · %s', $item->createdAt->format('Y-m-d H:i:s T'), $this->author($item), (string) $this->phraser->phrase($item));
    }

    /**
     * The author of the phrases, unless user names are hidden: the author name resolver of the application could give
     * it back.
     */
    private function author(HistoryItem $item): string
    {
        if ($this->options->exposeUsername) {
            return $this->phraser->author($item);
        }

        return $this->phraser->author($item, null === $item->userId || '' === $item->userId ? null : 'user #'.$item->userId);
    }
}
