<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\User;

use DH\Auditor\User\User;
use DH\Auditor\User\UserInterface as AuditorUserInterface;
use DH\Auditor\User\UserProviderInterface;
use Illuminate\Support\Facades\Auth;

final class UserProvider implements UserProviderInterface
{
    public function __invoke(): ?AuditorUserInterface
    {
        $user = Auth::user();

        if (null === $user) {
            return null;
        }

        $id = $user->getAuthIdentifier();
        $identifier = \is_scalar($id) ? (string) $id : null;

        // The email of an Eloquent user is a magic attribute: read it through __get(), not property_exists()
        $email = $user->email ?? null;
        $username = \is_string($email) && '' !== $email ? $email : $identifier;

        if (null === $identifier && null === $username) {
            return null;
        }

        return new User($identifier ?? '', $username, $user::class);
    }
}
