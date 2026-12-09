<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Concerns;

use DH\Auditor\History\Change;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\RootQuery;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads the audit history of a model through the reader of the Eloquent provider: the "view" role of the model and the
 * "read_scope" option apply.
 *
 *     $post->auditHistory()->fetch(20);              // a page of its history, entries of the models indexed under it included
 *     $post->lastAuditChange('title')?->entry->blame; // who last changed a field, and when (entry->createdAt)
 *
 * @mixin Model
 */
trait HasAuditHistory
{
    /**
     * The history of the model: its own entries and those of the models indexed under it (#[AuditRoot], the "roots"
     * option), most recent first, read by cursor pages (RootQuery::fetch(), fetchTransactions()).
     *
     * @param array<string, mixed> $options options of Reader::createRootQuery(): include, paths, self, type, blame_id, changed_field, blame_origin
     */
    public function auditHistory(array $options = []): RootQuery
    {
        return $this->auditReader()->createRootQuery(static::class, $this->auditKey(), $options);
    }

    /**
     * The last change of a field of the model, or its creation when the field never changed since, or null when nothing
     * was audited.
     *
     * @param array<string, mixed> $options options of Reader::createQuery()
     */
    public function lastAuditChange(string $field, array $options = []): ?Change
    {
        return $this->lastAuditChanges([$field], $options)[$field] ?? null;
    }

    /**
     * The last change of each field (see lastAuditChange()), by field.
     *
     * @param list<string>         $fields
     * @param array<string, mixed> $options options of Reader::createQuery()
     *
     * @return array<string, ?Change>
     */
    public function lastAuditChanges(array $fields, array $options = []): array
    {
        return $this->auditReader()->getLastChanges(static::class, $this->auditKey(), $fields, $options);
    }

    private function auditReader(): Reader
    {
        return Container::getInstance()->make(Reader::class);
    }

    private function auditKey(): int|string
    {
        $key = $this->getKey();
        if ($key instanceof \Stringable) {
            $key = (string) $key;
        }

        if (\is_int($key) || (\is_string($key) && '' !== $key)) {
            return $key;
        }

        throw new \LogicException(\sprintf('The %s model has no key: save it before reading its audit history.', static::class));
    }
}
