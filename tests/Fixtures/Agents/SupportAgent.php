<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Agents;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;

final class SupportAgent implements Agent, HasTools
{
    use Promptable;

    public function instructions(): string
    {
        return 'Help the customers.';
    }

    public function tools(): iterable
    {
        return [new RenamePost(), new EditorAgent()];
    }
}
