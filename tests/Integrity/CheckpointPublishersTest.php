<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Integrity;

use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\AuditorLaravel\Integrity\CheckpointPublishers;
use DH\AuditorLaravel\Tests\Fixtures\Integrity\MemoryCheckpointPublisher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(CheckpointPublishers::class)]
final class CheckpointPublishersTest extends TestCase
{
    public function testEveryPublisherIsTriedThenTheFirstFailureIsThrown(): void
    {
        $up = new MemoryCheckpointPublisher();
        $checkpoint = new Checkpoint('posts_audit', CheckpointKind::Seal, 1, str_repeat('a', 64), null, createdAt: new \DateTimeImmutable('2026-12-17 12:00:00'), id: 1);

        try {
            new CheckpointPublishers([new MemoryCheckpointPublisher(fails: true), static fn (): never => throw new \LogicException('Not buildable.'), static fn (): MemoryCheckpointPublisher => $up])($checkpoint);
            $this->fail('The failure of a publisher should be thrown.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertSame('The publisher is down.', $runtimeException->getMessage(), 'The first failure is thrown.');
        }

        $this->assertSame([$checkpoint], $up->published, 'Every publisher is tried, a publisher that cannot be built included.');
    }
}
