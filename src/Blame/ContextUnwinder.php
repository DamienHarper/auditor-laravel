<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Blame;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;

/**
 * Removes a context from the stack when its unit of work (a command, a job) ends.
 *
 * @internal
 */
final class ContextUnwinder
{
    /**
     * Pops the given context and the contexts pushed after it and left on the stack. When the context is no longer on
     * the stack (it was reset meanwhile), the stack is left as it is.
     */
    public static function unwindTo(BlameContextStack $stack, BlameContext $context): void
    {
        $popped = [];

        while (($current = $stack->pop()) instanceof BlameContext) {
            if ($current === $context) {
                return;
            }

            $popped[] = $current;
        }

        foreach (array_reverse($popped) as $current) {
            $stack->push($current);
        }
    }
}
