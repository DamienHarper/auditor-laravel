<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\History;

use DH\AuditorLaravel\Attribute\AsChangeDescriber;
use Illuminate\Container\Container;
use Illuminate\Container\EntryNotFoundException;
use Illuminate\Contracts\Container\BindingResolutionException;
use Psr\Container\ContainerInterface;

/**
 * The change describers of the "change_describers" option, keyed "FQCN::field" for a field and "FQCN" for a model as
 * their #[AsChangeDescriber] attributes say, built by the current container at each use (a singleton or scoped
 * binding of the application is honored).
 */
final readonly class ChangeDescriberLocator implements ContainerInterface
{
    /**
     * @var array<string, class-string<ChangeDescriberInterface>> describer class by key
     */
    private array $describers;

    /**
     * @param list<mixed> $classes the "change_describers" option
     *
     * @throws \InvalidArgumentException when a class is no describer, has no #[AsChangeDescriber], or two describe the same changes
     */
    public function __construct(array $classes)
    {
        $describers = [];
        foreach ($classes as $class) {
            if (!\is_string($class) || !is_a($class, ChangeDescriberInterface::class, true)) {
                throw new \InvalidArgumentException(\sprintf('The "change_describers" option lists %s, which is not a class implementing %s.', \is_string($class) ? '"'.$class.'"' : get_debug_type($class), ChangeDescriberInterface::class));
            }

            $attributes = new \ReflectionClass($class)->getAttributes(AsChangeDescriber::class);
            if ([] === $attributes) {
                throw new \InvalidArgumentException(\sprintf('The change describer %s needs an #[%s] attribute naming the model it describes.', $class, AsChangeDescriber::class));
            }

            foreach ($attributes as $attribute) {
                $describer = $attribute->newInstance();
                if ('' === $describer->entity || '' === $describer->field) {
                    throw new \InvalidArgumentException(\sprintf('The #[%s] attribute of %s needs a model class and, when given, a field name.', AsChangeDescriber::class, $class));
                }

                $key = null === $describer->field ? $describer->entity : $describer->entity.'::'.$describer->field;
                if (isset($describers[$key])) {
                    throw new \InvalidArgumentException(\sprintf('The change describers %s and %s both describe the changes of %s.', $describers[$key], $class, $key));
                }

                $describers[$key] = $class;
            }
        }

        ksort($describers);
        $this->describers = $describers;
    }

    public function has(string $id): bool
    {
        return isset($this->describers[$id]);
    }

    /**
     * @throws EntryNotFoundException     when no describer has that key
     * @throws BindingResolutionException when the container gives something else than a describer
     */
    public function get(string $id): ChangeDescriberInterface
    {
        if (!isset($this->describers[$id])) {
            throw new EntryNotFoundException(\sprintf('No change describer describes the changes of %s.', $id));
        }

        $describer = Container::getInstance()->make($this->describers[$id]);
        if (!$describer instanceof ChangeDescriberInterface) {
            throw new BindingResolutionException(\sprintf('The container gives a %s for "%s", which is not a %s.', get_debug_type($describer), $this->describers[$id], ChangeDescriberInterface::class));
        }

        return $describer;
    }
}
