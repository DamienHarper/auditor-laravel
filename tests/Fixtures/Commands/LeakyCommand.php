<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Commands;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use Illuminate\Console\Command;

/**
 * Leaves a context on the stack.
 */
final class LeakyCommand extends Command
{
    protected $signature = 'app:leaky';

    public function handle(BlameContextStack $stack): void
    {
        $stack->push(new BlameContext('sync'));
    }
}
