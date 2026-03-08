<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Facades;

use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use Illuminate\Support\Facades\Facade;

/**
 * @method static Reader createQuery(string $entity, array $options = [])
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
