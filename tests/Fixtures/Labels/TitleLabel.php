<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Labels;

use DH\Auditor\Contract\DiffLabelResolverInterface;
use Illuminate\Contracts\Config\Repository;

/**
 * Labels a title with the prefix of the "auditor_test.title_prefix" option (autowired dependency); no label for
 * "Untitled".
 */
final readonly class TitleLabel implements DiffLabelResolverInterface
{
    public function __construct(private Repository $config) {}

    public function __invoke(mixed $value): ?string
    {
        if ('Untitled' === $value || !\is_string($value)) {
            return null;
        }

        $prefix = $this->config->get('auditor_test.title_prefix', 'Title: ');

        return (\is_string($prefix) ? $prefix : '').$value;
    }
}
