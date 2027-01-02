<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Debugbar;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Eloquent\Auditing\NotAuditedReason;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\AuditorLaravel\Tests\Debugbar\WriteRecorderTest;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;

/**
 * Records the writes of a request and the audit entries that tell them.
 *
 * The changes that are not audited are, for most of them, those that fire no event: the writes are found in the queries,
 * and the call stack tells which model writes, or that none does.
 *
 * @internal
 *
 * @see WriteRecorderTest
 */
final class WriteRecorder
{
    public const int LIMIT = 1_000;

    private const array INSERTS = ['performInsert', 'performInsertOrIgnore'];

    private const array UPDATES = ['performUpdate', 'incrementOrDecrement', 'incrementOrDecrementEach'];

    private const array DELETES = ['performDeleteOnModel', 'runSoftDelete'];

    /** @var list<RecordedWrite> */
    private array $writes = [];

    private int $leftOut = 0;

    /** @var null|array{Connection, string, RecordedWrite} last query recorded, while its DirectQueryEvent may come */
    private ?array $lastQuery = null;

    /** the event of a query not recorded yet: which listener of the query runs first depends on the application */
    private ?DirectQueryEvent $directQuery = null;

    /** @var null|array<string, class-string<Model>> audited models by connection and table */
    private ?array $tables = null;

    public function reset(): void
    {
        $this->writes = [];
        $this->leftOut = 0;
        $this->tables = null;
        $this->lastQuery = null;
        $this->directQuery = null;
    }

    /**
     * @return list<RecordedWrite>
     */
    public function writes(): array
    {
        foreach ($this->writes as $write) {
            $write->settle();
        }

        return $this->writes;
    }

    /**
     * Number of writes not recorded, beyond the limit.
     */
    public function leftOut(): int
    {
        return $this->leftOut;
    }

    public function onQuery(QueryExecuted $event): void
    {
        $table = WriteStatement::table($event->sql);
        if (null === $table || $event->connection->pretending()) {
            return;
        }

        $writer = null;
        $relation = null;
        $function = '';
        $touches = false;
        $file = null;
        $line = null;
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $object = $frame['object'] ?? null;
            $touches = $touches || ($object instanceof Relation && 'touch' === $frame['function']);
            if (null === $writer && $this->isWriter($object, $frame['function'], $event->connection, $table)) {
                $writer = $object;
                $function = $frame['function'];
            }

            if ($writer instanceof Pivot && $object instanceof BelongsToMany) {
                $relation ??= $object;
            }

            // the code of the application: what called it does not write by itself
            if (isset($frame['file']) && !str_contains(str_replace('\\', '/', $frame['file']), '/vendor/')) {
                $file = $frame['file'];
                $line = $frame['line'] ?? null;

                break;
            }
        }

        $write = match (true) {
            $writer instanceof Pivot => $this->pivotWrite($writer, $function, $relation?->getRelationName(), $event->connection, $file, $line),
            $writer instanceof Model => $this->modelWrite($writer, $function, $event->connection, $file, $line),
            $writer instanceof BelongsToMany => $this->relationWrite($writer, $event->sql, $file, $line),
            default => $this->directWrite($event, $table, $touches, $file, $line),
        };
        if (!$write instanceof RecordedWrite) {
            return;
        }

        $this->add($write);
        // the write of a model that an entry will tell is no direct query, though its SQL may be the one of the next one
        $this->lastQuery = $write->outcome instanceof Outcome ? [$event->connection, $event->sql, $write] : null;
        if ($this->directQuery instanceof DirectQueryEvent) {
            $this->onDirectQuery($this->directQuery);
            $this->directQuery = null;
        }
    }

    /**
     * What "auditor.direct_queries" made of a query that fires no event of a model.
     */
    public function onDirectQuery(DirectQueryEvent $event): void
    {
        if (null !== $this->lastQuery && [$event->connection, $event->sql] === [$this->lastQuery[0], $this->lastQuery[1]]) {
            $this->lastQuery[2]->applyDirectQuery($event);
            $this->lastQuery = null;

            return;
        }

        $this->directQuery = $event;
    }

    /**
     * The changes of a nested transaction become those of its parent.
     */
    public function onCommit(TransactionCommitted $event): void
    {
        foreach ($this->writes as $write) {
            if ($write->connection === $event->connection) {
                $write->level = min($write->level, $event->connection->transactionLevel());
            }
        }
    }

    public function onRollBack(TransactionRolledBack $event): void
    {
        foreach ($this->writes as $write) {
            if ($write->connection === $event->connection && $write->level > $event->connection->transactionLevel()) {
                $write->isRolledBack = true;
            }
        }
    }

    /**
     * An audit entry about to be written.
     */
    public function onEntry(LifecycleEvent $event): void
    {
        $payload = $event->getPayload();
        $diffs = \is_string($payload['diffs'] ?? null) ? json_decode($payload['diffs'], true) : null;
        if (\is_array($diffs) && true === ($diffs['direct'] ?? null)) {
            // told by its query, which may change many rows
            return;
        }

        $type = \is_string($payload['type'] ?? null) ? $payload['type'] : '';
        $entity = \is_string($payload['entity'] ?? null) ? $payload['entity'] : '';
        $id = \is_scalar($payload['object_id'] ?? null) ? (string) $payload['object_id'] : '';

        $write = array_find($this->writes, static fn (RecordedWrite $write): bool => $write->isToldBy($type, $entity, $id));
        if ($write instanceof RecordedWrite) {
            $write->outcome = Outcome::Audited;
            // the key of a model may change afterwards
            $write->id = $id;
            $write->fields = $this->fields($diffs);

            return;
        }

        // beyond the limit, it is the entry of a write already counted
        if (0 === $this->leftOut) {
            $this->add(new RecordedWrite($type, $entity, $this->fields($diffs), Outcome::Audited, id: $id));
        }
    }

    private function add(RecordedWrite $write): void
    {
        if (\count($this->writes) >= self::LIMIT) {
            ++$this->leftOut;

            return;
        }

        $this->writes[] = $write;
    }

    /**
     * Whether $object is the model, or the many-to-many relation, that writes $table in $function.
     */
    private function isWriter(?object $object, string $function, Connection $connection, string $table): bool
    {
        return match (true) {
            $object instanceof Pivot && 'delete' === $function => $this->table($connection, $object->getTable()) === $table,
            $object instanceof Model => (\in_array($function, [...self::INSERTS, ...self::DELETES], true) || (\in_array($function, self::UPDATES, true) && $object->exists))
                && $this->table($connection, $object->getTable()) === $table,
            $object instanceof BelongsToMany => $this->table($connection, $object->getTable()) === $table,
            default => false,
        };
    }

    private function modelWrite(Model $model, string $function, Connection $connection, ?string $file, ?int $line): RecordedWrite
    {
        $provider = $this->provider();
        $type = $this->type($function);
        $fields = 'update' === $type ? array_keys($model->getDirty()) : [];

        // Laravel sets the update date once the auditor has read the changes: it is only one of them for touch()
        if ($model->usesTimestamps() && 1 < \count($fields)) {
            $fields = array_values(array_diff($fields, [$model->getUpdatedAtColumn()]));
        }

        $outcome = null;
        $explanation = null;
        $reason = $provider->getNotAuditedReason($model);
        if ($reason instanceof NotAuditedReason) {
            [$outcome, $explanation] = [Outcome::NotAudited, $reason->describe()];
        } elseif (!$provider->isListeningTo(Model::getEventDispatcher())) {
            [$outcome, $explanation] = [Outcome::Missing, 'the events of the models are muted (saveQuietly(), deleteQuietly(), withoutEvents()…)'];
        } elseif ([] !== $fields && array_all($fields, static fn (string $field): bool => $provider->getNotAuditedReason($model, $field) instanceof NotAuditedReason)) {
            [$outcome, $explanation] = [Outcome::NotAudited, 'none of the changed fields is audited'];
        }

        return new RecordedWrite($type, $model::class, $fields, $outcome, $explanation, $file, $line, model: $model, connection: $connection, level: $connection->transactionLevel());
    }

    /**
     * A pivot that has its class: attach() and detach() are audited on the model they are called on.
     */
    private function pivotWrite(Pivot $pivot, string $function, ?string $relation, Connection $connection, ?string $file, ?int $line): RecordedWrite
    {
        $type = $this->type($function);
        $parent = $pivot->pivotParent;
        if (!$parent instanceof Model) {
            return new RecordedWrite($type, $pivot::class, [], Outcome::NotAudited, 'a pivot is only audited through attach() and detach(), on the model they are called on', $file, $line);
        }

        $reason = $this->provider()->getNotAuditedReason($parent);
        if ('update' === $type) {
            return $reason instanceof NotAuditedReason
                ? new RecordedWrite($type, $pivot::class, array_keys($pivot->getDirty()), Outcome::NotAudited, \sprintf('%s: %s', $parent::class, $reason->describe()), $file, $line)
                : new RecordedWrite($type, $pivot::class, array_keys($pivot->getDirty()), Outcome::Missing, 'the extra columns of a pivot are never audited', $file, $line);
        }

        [$outcome, $explanation] = match (true) {
            $reason instanceof NotAuditedReason => [Outcome::NotAudited, $reason->describe()],
            null !== $relation && $this->isRelationIgnored($parent, $relation) => [Outcome::NotAudited, 'the relation is ignored'],
            !$this->provider()->isListeningTo(Model::getEventDispatcher()) => [Outcome::Missing, 'the events of the models are muted (withoutEvents()…)'],
            default => [null, null],
        };

        return new RecordedWrite('insert' === $type ? 'associate' : 'dissociate', $parent::class, null === $relation ? [] : [$relation], $outcome, $explanation, $file, $line, model: $parent, connection: $connection, level: $connection->transactionLevel());
    }

    /**
     * A many-to-many relation that writes its table without a pivot model.
     *
     * @param BelongsToMany<Model, Model> $relation
     */
    private function relationWrite(BelongsToMany $relation, string $sql, ?string $file, ?int $line): RecordedWrite
    {
        $parent = $relation->getParent();
        $name = $relation->getRelationName();
        $subject = $parent::class.'::'.$name.'()';
        $type = mb_strtoupper(strtok(mb_trim($sql), " \n\t") ?: '');
        $reason = $this->provider()->getNotAuditedReason($parent);

        return match (true) {
            $reason instanceof NotAuditedReason => new RecordedWrite($type, $subject, [], Outcome::NotAudited, $reason->describe(), $file, $line, $sql),
            $this->isRelationIgnored($parent, $name) => new RecordedWrite($type, $subject, [], Outcome::NotAudited, 'the relation is ignored', $file, $line, $sql),
            default => new RecordedWrite($type, $subject, [], Outcome::Missing, 'the relation has no pivot class: add ->using()', $file, $line, $sql),
        };
    }

    /**
     * A relation is ignored as a column is, but "audited_columns" does not apply to it.
     */
    private function isRelationIgnored(Model $parent, string $relation): bool
    {
        return \in_array($this->provider()->getNotAuditedReason($parent, $relation), [NotAuditedReason::FieldIgnored, NotAuditedReason::FieldIgnoredGlobally], true);
    }

    /**
     * A statement that no model runs: only worth telling on the table of an audited model.
     */
    private function directWrite(QueryExecuted $event, string $table, bool $touches, ?string $file, ?int $line): ?RecordedWrite
    {
        $model = $this->auditedTables()[$event->connectionName.' '.$table] ?? null;
        if (null === $model || $this->provider()->getNotAuditedReason($model) instanceof NotAuditedReason) {
            return null;
        }

        return new RecordedWrite(
            mb_strtoupper(strtok(mb_trim($event->sql), " \n\t") ?: ''),
            $model,
            [],
            $touches ? Outcome::NotAudited : Outcome::Missing,
            $touches ? 'Laravel updates the timestamps of a touched model with a query ($touches, touch())' : 'a query fires no model event',
            $file,
            $line,
            $event->sql,
            connection: $event->connection,
            level: $event->connection->transactionLevel(),
        );
    }

    /**
     * @return array<string, class-string<Model>>
     */
    private function auditedTables(): array
    {
        if (null === $this->tables) {
            $this->tables = [];
            $configuration = $this->provider()->getConfiguration();
            \assert($configuration instanceof Configuration);   // helps PHPStan
            foreach (array_keys($configuration->getEntities()) as $model) {
                if (is_subclass_of($model, Model::class)) {
                    $instance = new $model();
                    $connection = $instance->getConnection();
                    $this->tables[$connection->getName().' '.$this->table($connection, $instance->getTable())] = $model;
                }
            }
        }

        return $this->tables;
    }

    /**
     * The name of a table in the statements of a connection, normalized.
     */
    private function table(Connection $connection, string $table): string
    {
        return WriteStatement::normalize($connection->getQueryGrammar()->wrapTable($table));
    }

    private function type(string $function): string
    {
        return match (true) {
            \in_array($function, self::INSERTS, true) => 'insert',
            \in_array($function, self::UPDATES, true) => 'update',
            default => 'remove',
        };
    }

    /**
     * The fields of an audit entry: the changed ones, or the relation of an association.
     *
     * @return list<string>
     */
    private function fields(mixed $diffs): array
    {
        if (!\is_array($diffs)) {
            return [];
        }

        if (\is_array($diffs['changes'] ?? null)) {
            return \array_map(\strval(...), array_keys($diffs['changes']));
        }

        $relation = \is_array($diffs['source'] ?? null) ? ($diffs['source']['field'] ?? null) : null;

        return \is_string($relation) ? [$relation] : [];
    }

    private function provider(): EloquentProvider
    {
        return Container::getInstance()->make(EloquentProvider::class);
    }
}
