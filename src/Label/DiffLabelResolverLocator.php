<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Label;

use DH\Auditor\Contract\DiffLabelResolverInterface;
use Illuminate\Container\Container;
use Illuminate\Container\EntryNotFoundException;
use Illuminate\Contracts\Container\BindingResolutionException;
use Psr\Container\ContainerInterface;

/**
 * Finds the #[DiffLabel] resolvers for the Eloquent provider, built by the current container at each use (a
 * singleton or scoped binding of the application is honored), without registration: any instantiable class
 * implementing DiffLabelResolverInterface, or an interface or abstract class extending it that the application binds.
 *
 * The has() of the Laravel container only knows the bound services, so it cannot be given to the provider as is.
 */
final class DiffLabelResolverLocator implements ContainerInterface
{
    /**
     * @var array<string, bool> whether a class is an instantiable resolver, by name
     */
    private static array $instantiable = [];

    /**
     * Tells whether the value names a resolver. The provider ignores anything else: it stores the values without label.
     */
    public static function isResolver(mixed $id): bool
    {
        if (!\is_string($id) || !is_a($id, DiffLabelResolverInterface::class, true)) {
            return false;
        }

        return (self::$instantiable[$id] ??= new \ReflectionClass($id)->isInstantiable()) || Container::getInstance()->bound($id);
    }

    public function has(string $id): bool
    {
        return self::isResolver($id);
    }

    /**
     * @throws EntryNotFoundException     when the id does not name a resolver
     * @throws BindingResolutionException when the container cannot build it, or gives something else
     */
    public function get(string $id): DiffLabelResolverInterface
    {
        if (!self::isResolver($id)) {
            throw new EntryNotFoundException(\sprintf('"%s" is neither an instantiable %s nor a bound interface or abstract class extending it.', $id, DiffLabelResolverInterface::class));
        }

        $resolver = Container::getInstance()->make($id);
        if (!$resolver instanceof DiffLabelResolverInterface) {
            throw new BindingResolutionException(\sprintf('The container gives a %s for "%s", which is not a %s.', get_debug_type($resolver), $id, DiffLabelResolverInterface::class));
        }

        return $resolver;
    }
}
