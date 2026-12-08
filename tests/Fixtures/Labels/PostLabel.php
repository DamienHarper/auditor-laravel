<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Labels;

use DH\Auditor\Contract\EntityLabelResolverInterface;
use DH\AuditorLaravel\Tests\Fixtures\Post;

/**
 * Labels a post with its title.
 */
final class PostLabel implements EntityLabelResolverInterface
{
    public function __invoke(object $entity): ?string
    {
        return $entity instanceof Post ? \sprintf('Post "%s"', $entity->title) : null;
    }
}
