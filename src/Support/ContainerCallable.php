<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Support;

use Illuminate\Container\Container;

/**
 * An invokable class named in the configuration, built by the current container at each call (a singleton or scoped
 * binding of the application is honored), so that it gets the services of the current request under Octane.
 *
 * @internal
 */
final readonly class ContainerCallable
{
    /**
     * @param string $class an invokable class, or a class name bound to a callable
     */
    public function __construct(private string $class) {}

    public function __invoke(mixed ...$arguments): mixed
    {
        return $this->resolve()(...$arguments);
    }

    /**
     * The instance of the class given by the current container.
     *
     * @throws \UnexpectedValueException when the container gives something that is not callable
     */
    public function resolve(): callable
    {
        $instance = Container::getInstance()->make($this->class);
        if (!\is_callable($instance)) {
            throw new \UnexpectedValueException(\sprintf('The container gives a %s for "%s", which is not callable.', get_debug_type($instance), $this->class));
        }

        return $instance;
    }
}
