<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\User;

use DH\Auditor\User\User;
use DH\Auditor\User\UserInterface as AuditorUserInterface;
use DH\Auditor\User\UserProviderInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;

/**
 * The authenticated user of the default guard (the one the auth middleware used), with the user who impersonates them
 * when an impersonator resolver is configured: Laravel has no impersonation of its own.
 */
final readonly class UserProvider implements UserProviderInterface
{
    private ?\Closure $impersonatorResolver;

    /**
     * @param null|callable(): ?Authenticatable $impersonatorResolver the user impersonating the authenticated one, if any
     */
    public function __construct(?callable $impersonatorResolver = null)
    {
        $this->impersonatorResolver = null === $impersonatorResolver ? null : $impersonatorResolver(...);
    }

    public function __invoke(): ?AuditorUserInterface
    {
        $user = Auth::user();

        if (null === $user) {
            return null;
        }

        $impersonator = null;
        if (null !== $this->impersonatorResolver) {
            $resolved = ($this->impersonatorResolver)();
            if (null !== $resolved && !$resolved instanceof Authenticatable) {
                throw new \UnexpectedValueException(\sprintf('The impersonator resolver must return an %s or null, %s returned.', Authenticatable::class, get_debug_type($resolved)));
            }

            $impersonator = $resolved instanceof Authenticatable ? $this->toAuditorUser($resolved) : null;
        }

        return $this->toAuditorUser($user, $impersonator);
    }

    private function toAuditorUser(Authenticatable $user, ?AuditorUserInterface $impersonator = null): ?AuditorUserInterface
    {
        $id = $user->getAuthIdentifier();
        $identifier = \is_scalar($id) ? (string) $id : null;

        // The email of an Eloquent user is a magic attribute: read it through __get(), not property_exists()
        $email = $user->email ?? null;
        $username = \is_string($email) && '' !== $email ? $email : $identifier;

        if (null === $identifier && null === $username) {
            return null;
        }

        return new User($identifier ?? '', $username, $user::class, $impersonator);
    }
}
