<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Agents;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\CanActAsTool;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;

/**
 * An agent that others call as a tool.
 */
final class EditorAgent implements Agent, CanActAsTool, HasTools
{
    use Promptable;

    public function name(): string
    {
        return 'editor';
    }

    public function description(): string
    {
        return 'Edits the posts.';
    }

    public function instructions(): string
    {
        return 'Edit the posts.';
    }

    public function tools(): iterable
    {
        return [new RenamePost()];
    }
}
