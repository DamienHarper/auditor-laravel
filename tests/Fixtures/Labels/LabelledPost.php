<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Labels;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\DiffLabel;
use DH\AuditorLaravel\Tests\Fixtures\Post;

#[Auditable]
#[DiffLabel(resolver: TitleLabel::class, field: 'title')]
class LabelledPost extends Post {}
