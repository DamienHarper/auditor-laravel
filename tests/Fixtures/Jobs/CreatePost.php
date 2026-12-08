<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Jobs;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;

final class CreatePost implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * @param bool        $fail            push a context, leave it on the stack and throw
     * @param bool        $withContext     create the post in a context of its own
     * @param bool        $dispatchAnother dispatch another job, on the database connection
     * @param null|string $command         run this command instead of creating the post
     */
    public function __construct(
        public string $title,
        public bool $fail = false,
        public bool $withContext = false,
        public bool $dispatchAnother = false,
        public ?string $command = null,
    ) {}

    public function handle(BlameContextStack $stack): void
    {
        if (null !== $this->command) {
            Artisan::call($this->command);

            return;
        }

        if ($this->withContext) {
            $stack->run(new BlameContext('import'), fn (): Post => Post::create(['title' => $this->title]));
        } else {
            Post::create(['title' => $this->title]);
        }

        if ($this->dispatchAnother) {
            self::dispatch($this->title.' (next)')->onConnection('database');
        }

        if ($this->fail) {
            $stack->push(new BlameContext('import'));

            throw new \RuntimeException('The job failed.');
        }
    }
}
