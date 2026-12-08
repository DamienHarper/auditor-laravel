<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures;

use DH\Auditor\Provider\Eloquent\Auditing\IgnoredColumnsResolverInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Ignores the body of a post titled "Draft".
 */
final class IgnoreDraftBody implements IgnoredColumnsResolverInterface
{
    public function __invoke(Model $model): array
    {
        return $model instanceof Post && 'Draft' === $model->title ? ['body'] : [];
    }
}
