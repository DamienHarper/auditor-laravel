<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Integrity;

use DH\Auditor\Integrity\Anchor\CheckpointPublisherInterface;

/**
 * A publisher that the container cannot build: no class is bound to it.
 */
interface UnboundCheckpointPublisher extends CheckpointPublisherInterface {}
