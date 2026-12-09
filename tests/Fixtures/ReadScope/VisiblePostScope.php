<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\ReadScope;

use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\AuditorLaravel\Tests\Fixtures\Post;

/**
 * Keeps the entries of the post whose id is in the "audit_test.visible_post" config key, read at each query (as a
 * tenant would be read from the current request); other models are left alone.
 */
final class VisiblePostScope
{
    public function __invoke(Query $query, string $entity): void
    {
        if (Post::class === $entity) {
            $query->addFilter(new SimpleFilter(Query::OBJECT_ID, (string) config('audit_test.visible_post')));
        }
    }
}
