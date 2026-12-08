<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Commands;

use DH\AuditorLaravel\Blame\ConsoleBlame;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use Illuminate\Console\Command;
use Illuminate\Console\Events\CommandFinished;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Receives the end of another command while it runs.
 */
final class ProbeCommand extends Command
{
    protected $signature = 'app:probe';

    public function handle(ConsoleBlame $consoleBlame): void
    {
        $consoleBlame->onCommandFinished(new CommandFinished('app:other', new ArrayInput([]), new NullOutput(), 0));
        Post::create(['title' => 'Probe']);
    }
}
