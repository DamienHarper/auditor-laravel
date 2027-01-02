<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Viewer;

use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\AuditorLaravel\History\Part\ObjectReference;
use Illuminate\Database\Eloquent\Model;

/**
 * Tells which objects named by the phrases of a page no longer exist, to mark them "(deleted)".
 *
 * The page primes the references it shows: one query per class (WHERE id IN …) finds the ones that still exist. A
 * reference not primed, or of a model that is not audited, is never marked. The query goes through the model, global
 * scopes included: an object hidden by a scope (soft deletes, tenant) is marked as deleted. Bound as a scoped service:
 * each request (or Octane request) starts empty.
 */
final class ObjectExistence
{
    /**
     * @var array<string, array<string, bool>> class => id => deleted
     */
    private array $deleted = [];

    public function __construct(private readonly EloquentProvider $provider) {}

    /**
     * @param iterable<ObjectReference> $references
     */
    public function prime(iterable $references): void
    {
        $ids = [];
        foreach ($references as $reference) {
            if (!isset($this->deleted[$reference->class][$reference->id])) {
                $ids[$reference->class][$reference->id] = true;
            }
        }

        foreach ($ids as $class => $classIds) {
            foreach ($this->existing($class, \array_map(\strval(...), array_keys($classIds))) ?? [] as $id => $exists) {
                $this->deleted[$class][$id] = !$exists;
            }
        }
    }

    public function isDeleted(ObjectReference $reference): bool
    {
        return $this->deleted[$reference->class][$reference->id] ?? false;
    }

    public function reset(): void
    {
        $this->deleted = [];
    }

    /**
     * @param list<string> $ids
     *
     * @return null|array<string, bool> id => exists; null when the class cannot be checked
     */
    private function existing(string $class, array $ids): ?array
    {
        if (!is_a($class, Model::class, true) || !$this->provider->isAuditable($class) || !new \ReflectionClass($class)->isInstantiable()) {
            return null;
        }

        $model = new $class();
        $key = $model->getKeyName();
        $integer = \in_array($model->getKeyType(), ['int', 'integer'], true);

        $exists = array_fill_keys($ids, false);
        $values = $integer ? array_values(\array_map(\intval(...), array_filter($ids, static fn (string $id): bool => 1 === preg_match('/^-?\d+$/', $id)))) : $ids;
        if ([] === $values) {
            return $exists;
        }

        /** @var array<mixed> $found */
        $found = $model->newQuery()->whereIn($model->qualifyColumn($key), $values)->toBase()->pluck($key)->all();
        foreach ($found as $id) {
            if (\is_int($id) || \is_string($id)) {
                $exists[(string) $id] = true;
            }
        }

        return $exists;
    }
}
