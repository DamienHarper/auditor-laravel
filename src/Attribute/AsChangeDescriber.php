<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Attribute;

use DH\AuditorLaravel\History\ChangeDescriberInterface;

/**
 * Registers a ChangeDescriberInterface service for the changes of a model, or of one of its attributes: list it in the "change_describers" option.
 *
 * @see ChangeDescriberInterface
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class AsChangeDescriber
{
    /**
     * @param class-string $entity FQCN of the audited model
     * @param null|string  $field  field described; null for every change of the entity no field describer takes
     */
    public function __construct(
        public string $entity,
        public ?string $field = null,
    ) {}
}
