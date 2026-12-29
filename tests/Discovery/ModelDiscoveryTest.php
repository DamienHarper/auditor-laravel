<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Discovery;

use DH\Auditor\Attribute\Auditable;
use DH\AuditorLaravel\Discovery\ModelDiscovery;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\AuditedArticle;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\Broken;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\DisabledArticle;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\Nested\AuditedComment;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\NeverLoaded;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\Order;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\PlainArticle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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
        // Not the plain model, the abstract one, the class that is not a model, a file that fails to load, nor a file
        // without class; a model declared after another class
        $this->assertSame(
            [AuditedArticle::class, DisabledArticle::class, AuditedComment::class, Order::class],
            new ModelDiscovery()->discover([__DIR__.'/../Fixtures/Discovery']),
        );
    }

    /**
     * In its own process: models() loads the class in other tests.
     */
    #[RunInSeparateProcess]
    public function testLoadsOnlyTheFilesThatNameTheAttribute(): void
    {
        new ModelDiscovery()->discover([__DIR__.'/../Fixtures/Discovery']);

        $this->assertFalse(class_exists(NeverLoaded::class, false));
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

    public function testListsEveryModel(): void
    {
        $this->assertSame(
            [AuditedArticle::class, DisabledArticle::class, AuditedComment::class, NeverLoaded::class, Order::class, PlainArticle::class],
            new ModelDiscovery()->models([__DIR__.'/../Fixtures/Discovery']),
        );
    }

    public function testTellsTheClassesItCannotLoad(): void
    {
        $directory = sys_get_temp_dir().'/auditor-discovery-'.bin2hex(random_bytes(4));
        mkdir($directory);
        file_put_contents($directory.'/Misplaced.php', '<?php namespace App\Elsewhere; use '.Auditable::class.'; #[Auditable] class Misplaced extends Model {}');

        try {
            $failures = new ModelDiscovery()->failures([__DIR__.'/../Fixtures/Discovery', $directory]);
        } finally {
            unlink($directory.'/Misplaced.php');
            rmdir($directory);
        }

        $this->assertSame(['App\Elsewhere\Misplaced', Broken::class], array_keys($failures));
        $this->assertStringContainsString('not found by the autoloader', $failures['App\Elsewhere\Misplaced']);
        $this->assertStringContainsString('Missing\BaseModel', $failures[Broken::class]);
    }
}
