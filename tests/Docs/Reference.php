<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Docs;

/**
 * The generated blocks of the documentation of this package.
 */
final class Reference
{
    public static function create(): MarkdownReference
    {
        return new MarkdownReference(static fn (string $kind, string $argument): string => match ($kind) {
            'config' => ConfigReference::render(\dirname(__DIR__, 2).'/config/auditor.php'),
            default => throw new \InvalidArgumentException(\sprintf('Unknown reference block "%s".', $kind)),
        });
    }
}
