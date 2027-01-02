<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Testing;

use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Assert;

/**
 * Assertions on the audit entries written by the code under test, for the tests of a Laravel application:
 *
 *     final class RenameUserTest extends TestCase
 *     {
 *         use InteractsWithAudits;
 *
 *         public function test_rename(): void
 *         {
 *             $user = User::factory()->create(['name' => 'John']);
 *             $user->update(['name' => 'Jane']);
 *
 *             $this->assertAuditCount(1, $user, type: 'update');
 *             $this->assertAuditCount(2, User::class, $user->id);
 *             $this->assertAuditFieldChanged($user, 'name', 'John', 'Jane');
 *         }
 *     }
 *
 * The entries are read from the audit tables without the role checks nor the "read_scope" of the reader. A model may
 * be given in place of its class and key: assertAuditFieldChanged(User::class, 'name', 'John', 'Jane', id: 42) is
 * the same as assertAuditFieldChanged($user, 'name', 'John', 'Jane') for user 42.
 */
trait InteractsWithAudits
{
    /**
     * Audit entries of a model class, most recent first, optionally of one object and of one type ("insert",
     * "update", "remove", "associate", "dissociate").
     *
     * @param class-string<Model>|Model $entity a model: its class and key
     *
     * @return list<Entry>
     */
    public function getAuditEntries(Model|string $entity, int|string|null $id = null, ?string $type = null): array
    {
        [$entity, $id] = $this->auditedObject($entity, $id);
        $provider = Container::getInstance()->make(EloquentProvider::class);
        if (!$provider->hasAuditTable($entity)) {
            Assert::fail(\sprintf('"%s" is not audited, or has no audit table.', $entity));
        }

        $query = new Query(
            Container::getInstance()->make(Reader::class)->getEntityAuditTableName($entity),
            $provider->getStorageServiceForEntity($entity)->getConnection(),
            $provider->getAuditor()->getConfiguration()->timezone,
        );
        $query->setEntity($entity)->addOrderBy(Query::CREATED_AT, 'DESC')->addOrderBy(Query::ID, 'DESC');

        if (null !== $id) {
            $query->addFilter(new SimpleFilter(Query::OBJECT_ID, (string) $id));
        }

        if (null !== $type) {
            if (null === TransactionType::tryFrom($type)) {
                throw new \InvalidArgumentException(\sprintf('Unknown audit entry type "%s": use one of "%s".', $type, implode('", "', array_column(TransactionType::cases(), 'value'))));
            }

            $query->addFilter(new SimpleFilter(Query::TYPE, $type));
        }

        return array_values($query->execute());
    }

    /**
     * @param class-string<Model>|Model $entity a model: its class and key
     */
    public function assertAuditCount(int $expected, Model|string $entity, int|string|null $id = null, ?string $type = null, string $message = ''): void
    {
        [$class, $id] = $this->auditedObject($entity, $id);

        Assert::assertCount($expected, $this->getAuditEntries($class, $id, $type), '' !== $message ? $message : \sprintf('%d audit entries of "%s"%s%s.', $expected, $class, null === $id ? '' : ' #'.$id, null === $type ? '' : ' of type "'.$type.'"'));
    }

    /**
     * Asserts that the most recent audit entry of the object that changed $field recorded it from $old to $new, as
     * stored in the diff (a #[DiffLabel] value is an array with "value" and "label", a #[Mask] value is masked). The keys
     * of array values are compared in any order. A JSON field whose change was recorded as a deep diff has no old and
     * new values: read its entry with getAuditEntries(). Only the insert and update entries are read: associations,
     * removals (their diff holds the last values with "full_snapshot_on_remove") and snapshots (audit:snapshot) are
     * not field changes.
     *
     * @param class-string<Model>|Model $entity a model, or a class with the key of the object in $id
     */
    public function assertAuditFieldChanged(Model|string $entity, string $field, mixed $old, mixed $new, int|string|null $id = null, string $message = ''): void
    {
        [$class, $id] = $this->auditedObject($entity, $id);
        if (null === $id) {
            throw new \InvalidArgumentException(\sprintf('assertAuditFieldChanged() needs the key of the %s object: give the model, or its key in $id.', $class));
        }

        foreach ($this->getAuditEntries($class, $id) as $entry) {
            // not field changes: the diff of an association has no "changes" (its keys are source, target...), a removal
            // or a snapshot records the state of the object
            if (!\in_array($entry->type, [TransactionType::Insert->value, TransactionType::Update->value], true) || $entry->isSnapshot()) {
                continue;
            }

            $diffs = $entry->getDiffs();
            if (!\array_key_exists($field, $diffs)) {
                continue;
            }

            if ($entry->isDeepDiff($field)) {
                Assert::fail('' !== $message ? $message : \sprintf('The last change of "%s" of "%s" #%s is a JSON deep diff, without old and new values: read it with getAuditEntries().', $field, $class, $id));
            }

            $change = $diffs[$field];
            if (!\is_array($change) || !\array_key_exists('old', $change) || !\array_key_exists('new', $change)) {
                Assert::fail('' !== $message ? $message : \sprintf('The last change of "%s" of "%s" #%s has no old and new values.', $field, $class, $id));
            }

            Assert::assertSame(
                ['old' => self::sortAuditValueKeys($old), 'new' => self::sortAuditValueKeys($new)],
                ['old' => self::sortAuditValueKeys($change['old']), 'new' => self::sortAuditValueKeys($change['new'])],
                '' !== $message ? $message : \sprintf('Last change of "%s" of "%s" #%s.', $field, $class, $id),
            );

            return;
        }

        Assert::fail('' !== $message ? $message : \sprintf('No audit entry of "%s" #%s changed "%s".', $class, $id, $field));
    }

    /**
     * The class and key of the audited object: a model gives both, and must have a key.
     *
     * @param class-string<Model>|Model $entity
     *
     * @return array{string, null|int|string}
     */
    private function auditedObject(Model|string $entity, int|string|null $id): array
    {
        if (\is_string($entity)) {
            return [mb_ltrim($entity, '\\'), $id];
        }

        if (null !== $id) {
            throw new \InvalidArgumentException(\sprintf('Give a %s model or its class and key, not both: the key is read from the model.', $entity::class));
        }

        $key = $entity->getKey();
        if ($key instanceof \Stringable) {
            $key = (string) $key;
        }

        if (!\is_int($key) && (!\is_string($key) || '' === $key)) {
            Assert::fail(\sprintf('The %s model has no key: save it before asserting on its audit entries.', $entity::class));
        }

        return [$entity::class, $key];
    }

    /**
     * Sorts the keys of the arrays of $value, recursively.
     */
    private static function sortAuditValueKeys(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }

        ksort($value);

        return \array_map(self::sortAuditValueKeys(...), $value);
    }
}
