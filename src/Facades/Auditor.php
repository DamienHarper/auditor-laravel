<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Facades;

use DH\Auditor\History\Change;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use Illuminate\Support\Facades\Facade;

/**
 * The reader of the Eloquent provider: every query goes through the "read_scope" option.
 *
 * @method static Query                       createQuery(string $entity, array<string, mixed> $options = [])
 * @method static array<string, null|Change>  getLastChanges(string $entity, int|string $id, list<string> $fields, array<string, mixed> $options = [])
 * @method static Query                       getFieldHistory(string $entity, null|int|string $id, string $field, array<string, mixed> $options = [])
 * @method static array<string, array<Entry>> getAuditsByTransactionId(string $transactionId)
 * @method static array<string, mixed>        paginate(Query $query, int $page = 1, ?int $pageSize = null)
 *
 * @see Reader
 */
class Auditor extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Reader::class;
    }
}
