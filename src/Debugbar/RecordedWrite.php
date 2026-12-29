<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Debugbar;

use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\DirectQueryOutcome;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;

/**
 * A write to the table of a model.
 *
 * @internal
 */
final class RecordedWrite
{
    /** Whether the transaction it was made in was rolled back, up to its level. */
    public bool $isRolledBack = false;

    /** Number of rows whose changes are audited, when the write is a direct query audited by "auditor.direct_queries". */
    public ?int $directChanges = null;

    /**
     * @param string       $type    operation, as in the audit entries, or the first word of a query
     * @param string       $subject class of the model
     * @param list<string> $fields  names of the changed fields
     * @param ?Outcome     $outcome null while an audit entry is expected
     * @param ?string      $file    file of the application the write comes from
     * @param ?string      $sql     the statement, without its values, when no model is written
     * @param int          $level   level of the transaction it was made in, 0 without transaction or once committed
     */
    public function __construct(
        public readonly string $type,
        public readonly string $subject,
        public array $fields,
        public ?Outcome $outcome,
        public ?string $reason = null,
        public readonly ?string $file = null,
        public readonly ?int $line = null,
        public readonly ?string $sql = null,
        public ?string $id = null,
        public readonly ?Model $model = null,
        public readonly ?Connection $connection = null,
        public int $level = 0,
    ) {}

    public function id(): ?string
    {
        $key = $this->model?->getKey();

        return $this->id ?? (\is_scalar($key) || $key instanceof \Stringable ? (string) $key : null);
    }

    /**
     * Whether the audit entry is the one of this write.
     */
    public function isToldBy(string $type, string $entity, string $id): bool
    {
        return !$this->outcome instanceof Outcome && !$this->isRolledBack && $this->type === $type && $this->subject === $entity && $this->id() === $id;
    }

    /**
     * What "auditor.direct_queries" made of a write that fires no event. A reported one stays suspicious: its changes
     * are not audited.
     */
    public function applyDirectQuery(DirectQueryEvent $event): void
    {
        if (DirectQueryOutcome::Audited === $event->outcome) {
            [$this->outcome, $this->reason, $this->directChanges] = [Outcome::Audited, null, $event->changes];
        } elseif (DirectQueryOutcome::NotAudited === $event->outcome) {
            [$this->outcome, $this->reason] = [Outcome::Missing, 'direct_queries could not audit it: '.$event->reason];
        }
    }

    /**
     * Settles what is still expected: no audit entry was dispatched.
     */
    public function settle(): void
    {
        // the entry is dispatched before it is written: a rollback removes it with the change
        $isPending = null !== $this->directChanges && 0 < $this->level;
        if ($this->outcome instanceof Outcome && (Outcome::Audited !== $this->outcome || (!$this->isRolledBack && !$isPending))) {
            return;
        }

        [$this->outcome, $this->reason] = match (true) {
            $this->isRolledBack => [Outcome::NotAudited, 'its transaction was rolled back'],
            0 < $this->level => [Outcome::NotAudited, 'its transaction is not committed yet'],
            'insert' === $this->type && $this->model instanceof Model && !$this->model->wasRecentlyCreated => [Outcome::NotAudited, 'the row already existed, nothing was inserted'],
            default => [Outcome::Missing, 'no audit entry was written: an observer returned false from created(), updated() or deleted(), or the values are the same once cast. Run "php artisan audit:doctor"'],
        };
    }
}
