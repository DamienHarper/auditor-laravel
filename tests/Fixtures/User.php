<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * An Eloquent user: its email is a magic attribute.
 */
final class User extends Authenticatable
{
    protected $table = 'users';

    protected $guarded = [];
}
