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

        $identifier = null;
        if (method_exists($user, 'getAuthIdentifier')) {
            $id = $user->getAuthIdentifier();
            $identifier = null !== $id ? (string) $id : null;
        }

        // Use email attribute if present (most common), otherwise fall back to auth identifier value
        $username = property_exists($user, 'email') || property_exists($user, 'email') && null !== $user->email
            ? (string) $user->email  // @phpstan-ignore-line
            : $identifier;

        if (null === $identifier && null === $username) {
            return null;
        }

        return new User($identifier ?? '', $username);
    }
}
