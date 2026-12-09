<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Viewer;

use DH\Auditor\Attribute\Security;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use Illuminate\Database\Eloquent\Model;

/**
 * Tells whether the current user can open the audit stream of a model class, applying the rules of the entity stream
 * page: the class must be auditable (otherwise 404) and the role checker must grant the "view" scope (otherwise 403).
 */
final readonly class ViewableEntity
{
    public function __construct(private EloquentProvider $provider) {}

    /**
     * @param class-string|Model $entity a model or a class name
     */
    public function isViewable(Model|string $entity): bool
    {
        $class = \is_string($entity) ? mb_ltrim($entity, '\\') : $entity::class;
        if (!$this->provider->isAuditable($class)) {
            return false;
        }

        $roleChecker = $this->provider->getAuditor()->getConfiguration()->getRoleChecker();

        return null === $roleChecker || (bool) $roleChecker($class, Security::VIEW_SCOPE);
    }
}
