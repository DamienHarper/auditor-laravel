<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Commands;

use DH\AuditorLaravel\Tests\Fixtures\Post;
use Illuminate\Console\Command;

final class ImportCommand extends Command
{
    protected $signature = 'app:import';

    public function handle(): void
    {
        Post::create(['title' => 'Imported']);
    }
}
