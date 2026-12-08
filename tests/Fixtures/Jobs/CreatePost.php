<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Jobs;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class CreatePost implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $title, public bool $fail = false) {}

    public function handle(BlameContextStack $stack): void
    {
        Post::create(['title' => $this->title]);

        if ($this->fail) {
            // a context left behind by a failing job
            $stack->push(new BlameContext('import'));

            throw new \RuntimeException('The job failed.');
        }
    }
}
