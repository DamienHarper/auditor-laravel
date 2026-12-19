<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Integrity;

use DH\Auditor\Integrity\Anchor\CheckpointPublisherInterface;
use DH\Auditor\Integrity\Checkpoint;
use DH\AuditorLaravel\Tests\Integrity\CheckpointPublishersTest;

/**
 * Copies a committed checkpoint outside of the database ("auditor.integrity.anchor"), as the bundle's
 * CheckpointAnchorListener: every publisher is tried, a publisher that cannot be built included (given as a closure,
 * built when used), then the first failure is thrown, so that the provider reports the checkpoint as stored but not
 * published (CheckpointDispatchException) and "audit:checkpoint" exits with 1.
 *
 * @see CheckpointPublishersTest
 */
final readonly class CheckpointPublishers
{
    /**
     * @param list<CheckpointPublisherInterface|(\Closure(): CheckpointPublisherInterface)> $publishers
     */
    public function __construct(private array $publishers) {}

    /**
     * @throws \Throwable the first failure of a publisher
     */
    public function __invoke(Checkpoint $checkpoint): void
    {
        $failure = null;
        foreach ($this->publishers as $publisher) {
            try {
                ($publisher instanceof \Closure ? $publisher() : $publisher)->publish($checkpoint);
            } catch (\Throwable $throwable) {
                $failure ??= $throwable;
            }
        }

        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }
}
