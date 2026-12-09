<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\History;

use Illuminate\Container\EntryNotFoundException;
use Psr\Container\ContainerInterface;

/**
 * Change describers by key ("FQCN::field" or "FQCN"), built by their factory at each get(), as the locator of the
 * service provider gives them to HistoryPhraser.
 */
final readonly class Describers implements ContainerInterface
{
    /**
     * @param array<string, \Closure(): mixed> $factories
     */
    public function __construct(private array $factories) {}

    public function has(string $id): bool
    {
        return isset($this->factories[$id]);
    }

    public function get(string $id): mixed
    {
        return isset($this->factories[$id]) ? ($this->factories[$id])() : throw new EntryNotFoundException($id);
    }
}
