<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Label;

use DH\Auditor\Contract\DiffLabelResolverInterface;
use Illuminate\Container\Container;
use Illuminate\Container\EntryNotFoundException;
use Psr\Container\ContainerInterface;

/**
 * Finds the #[DiffLabel] resolvers for the Eloquent provider: any class implementing DiffLabelResolverInterface,
 * built by the current container (autowired, or as bound by the application), without registering it.
 *
 * The has() of the Laravel container only knows the bound services, so it cannot be given to the provider as is.
 */
final readonly class DiffLabelResolverLocator implements ContainerInterface
{
    public function has(string $id): bool
    {
        return is_a($id, DiffLabelResolverInterface::class, true);
    }

    /**
     * @throws EntryNotFoundException when the class is not a DiffLabelResolverInterface
     */
    public function get(string $id): DiffLabelResolverInterface
    {
        if (!$this->has($id)) {
            throw new EntryNotFoundException(\sprintf('"%s" is not a %s.', $id, DiffLabelResolverInterface::class));
        }

        $resolver = Container::getInstance()->make($id);
        \assert($resolver instanceof DiffLabelResolverInterface);

        return $resolver;
    }
}
