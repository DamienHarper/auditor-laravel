<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Security;

use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Security\RoleCheckerInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Grants a scope ("view") of an entity when the entity sets no role for it, or when the user authenticated by the
 * default guard (the user of Gate::allows()) passes one of its Gate abilities. Without user, an entity that sets roles
 * is refused, as in auditor-bundle: commands and queued jobs included.
 */
final readonly class RoleChecker implements RoleCheckerInterface
{
    /**
     * The container is used to lazily resolve EloquentProvider at call time,
     * avoiding a circular dependency during the registration phase.
     */
    public function __construct(private Container $container) {}

    public function __invoke(string $entity, string $scope): bool
    {
        $provider = $this->container->make(EloquentProvider::class);

        \assert($provider->getConfiguration() instanceof Configuration);
        $entities = $provider->getConfiguration()->getEntities();

        /** @var null|array<string, mixed> $entityConfig */
        $entityConfig = $entities[$entity] ?? null;

        /** @var null|array<string, list<string>> $roles */
        $roles = \is_array($entityConfig) ? ($entityConfig['roles'] ?? null) : null;

        if (null === $roles || !\array_key_exists($scope, $roles)) {
            // No roles for this scope → access granted
            return true;
        }

        // The user of the Gate, not the blame user provider: a custom user_provider or a failing impersonator_resolver
        // must not change who is checked
        $user = Auth::user();

        if (null === $user) {
            return false;
        }

        $gate = Gate::forUser($user);

        return array_any($roles[$scope], static fn (string $role): bool => $gate->allows($role));
    }
}
