<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Support;

use Illuminate\Container\Container;

/**
 * An invokable class named in the configuration, built by the current container at its first call in that container,
 * then reused in it: once per request under Octane (each request has its own container), so that the class gets the
 * services of the current request, as a scoped binding.
 *
 * @internal
 */
final readonly class ContainerCallable
{
    /**
     * @var \WeakMap<Container, callable>
     */
    private \WeakMap $instances;

    /**
     * @param class-string $class
     */
    public function __construct(private string $class)
    {
        $this->instances = new \WeakMap();
    }

    public function __invoke(mixed ...$arguments): mixed
    {
        return $this->resolve()(...$arguments);
    }

    /**
     * The instance of the class in the current container.
     *
     * @throws \UnexpectedValueException when the container gives something that is not callable
     */
    public function resolve(): callable
    {
        $container = Container::getInstance();
        if (!isset($this->instances[$container])) {
            $instance = $container->make($this->class);
            if (!\is_callable($instance)) {
                throw new \UnexpectedValueException(\sprintf('The container gives a %s for "%s", which is not callable.', get_debug_type($instance), $this->class));
            }

            $this->instances[$container] = $instance;
        }

        return $this->instances[$container];
    }
}
