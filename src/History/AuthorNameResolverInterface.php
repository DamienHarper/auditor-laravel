<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\History;

use DH\Auditor\History\HistoryItem;

/**
 * Gives the current name of the author of an action, instead of the name recorded at the time of the change.
 *
 * Bind this interface to your implementation in a service provider:
 *
 *     $this->app->singleton(AuthorNameResolverInterface::class, AuthorNameResolver::class);
 *
 * Called once per action: cache the names the implementation looks up.
 */
interface AuthorNameResolverInterface
{
    /**
     * @return null|string the current name of the user, or null when the user no longer exists
     */
    public function resolve(int|string $userId, HistoryItem $item): ?string;
}
