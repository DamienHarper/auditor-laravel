<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Commands;

use DH\AuditorLaravel\Tests\Fixtures\Post;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

final class OuterCommand extends Command
{
    protected $signature = 'app:outer';

    public function handle(): void
    {
        // Artisan::call() raises the command events, unlike $this->call()
        Artisan::call('app:import');
        Post::create(['title' => 'Outer']);
    }
}
