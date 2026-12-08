<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Discovery;

use DH\AuditorLaravel\Discovery\ModelDiscovery;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\AuditedArticle;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\DisabledArticle;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\Nested\AuditedComment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ModelDiscovery::class)]
#[Small]
final class ModelDiscoveryTest extends TestCase
{
    public function testFindsTheAuditableModels(): void
    {
        // Not the plain model, the abstract one, the class that is not a model, nor a file without class
        $this->assertSame(
            [AuditedArticle::class, DisabledArticle::class, AuditedComment::class],
            new ModelDiscovery()->discover([__DIR__.'/../Fixtures/Discovery']),
        );
    }

    public function testSkipsMissingDirectories(): void
    {
        $this->assertSame(
            [AuditedComment::class],
            new ModelDiscovery()->discover([__DIR__.'/../Fixtures/Discovery/Nested', __DIR__.'/missing', 42]),
        );
    }

    public function testFindsNothingWithoutDirectory(): void
    {
        $this->assertSame([], new ModelDiscovery()->discover([]));
    }
}
