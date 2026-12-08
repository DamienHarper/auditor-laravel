<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Facades;

use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use Illuminate\Support\Facades\Facade;

/**
 * @method static Query createQuery(string $entity, array $options = [])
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
