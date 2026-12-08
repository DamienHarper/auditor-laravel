<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Discovery;

use DH\Auditor\Attribute\Auditable;
use Illuminate\Database\Eloquent\Model;

// A reference to Model::class before the class declaration must not be taken for it
const ARTICLE_BASE = Model::class;

#[Auditable]
final class AuditedArticle extends Model
{
    protected $table = 'articles';

    public function makeAnonymous(): object
    {
        return new class {};
    }
}
