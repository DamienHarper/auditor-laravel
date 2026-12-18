<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Console;

use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A console output whose standard and error outputs are buffers.
 */
final class BufferedConsoleOutput extends BufferedOutput implements ConsoleOutputInterface
{
    private BufferedOutput $error;

    public function __construct()
    {
        parent::__construct();
        $this->error = new BufferedOutput();
    }

    public function getErrorOutput(): BufferedOutput
    {
        return $this->error;
    }

    public function setErrorOutput(OutputInterface $error): void
    {
        if (!$error instanceof BufferedOutput) {
            throw new \LogicException('The error output must be a buffer.');
        }

        $this->error = $error;
    }

    public function section(): ConsoleSectionOutput
    {
        throw new \LogicException('Not used.');
    }
}
