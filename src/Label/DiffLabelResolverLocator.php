<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Label;

use DH\Auditor\Contract\DiffLabelResolverInterface;
use DH\AuditorLaravel\Support\ContainerCallable;
use Illuminate\Container\EntryNotFoundException;
use Psr\Container\ContainerInterface;

/**
 * Finds the #[DiffLabel] resolvers for the Eloquent provider: any instantiable class implementing
 * DiffLabelResolverInterface, built by the current container (autowired, or as bound by the application) at its
 * first use in that container, without registration.
 *
 * The has() of the Laravel container only knows the bound services, so it cannot be given to the provider as is.
 */
final class DiffLabelResolverLocator implements ContainerInterface
{
    /**
     * @var array<class-string<DiffLabelResolverInterface>, ContainerCallable>
     */
    private array $resolvers = [];

    /**
     * Tells whether the class is a resolver: an interface, an abstract class or anything else is ignored by the
     * provider, which stores the values without label.
     */
    public static function isResolver(mixed $class): bool
    {
        return \is_string($class) && is_a($class, DiffLabelResolverInterface::class, true) && new \ReflectionClass($class)->isInstantiable();
    }

    public function has(string $id): bool
    {
        return self::isResolver($id);
    }

    /**
     * @throws EntryNotFoundException when the class is not a resolver
     */
    public function get(string $id): DiffLabelResolverInterface
    {
        if (!self::isResolver($id)) {
            throw new EntryNotFoundException(\sprintf('"%s" is not an instantiable %s.', $id, DiffLabelResolverInterface::class));
        }

        /** @var class-string<DiffLabelResolverInterface> $id */
        $resolver = ($this->resolvers[$id] ??= new ContainerCallable($id))->resolve();
        \assert($resolver instanceof DiffLabelResolverInterface);

        return $resolver;
    }
}
