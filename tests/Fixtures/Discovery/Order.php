<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Discovery;

use DH\Auditor\Attribute\Auditable;
use Illuminate\Database\Eloquent\Model;

// A class declared before the model must not hide it
final class OrderStatus {}

#[Auditable]
final class Order extends Model
{
    protected $table = 'orders';
}
