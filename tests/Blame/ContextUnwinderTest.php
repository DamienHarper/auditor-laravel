<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Blame;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use DH\AuditorLaravel\Blame\ContextUnwinder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
#[CoversClass(ContextUnwinder::class)]
final class ContextUnwinderTest extends TestCase
{
    public function testTheContextGoesWithTheContextsPushedAfterIt(): void
    {
        $stack = new BlameContextStack();
        $outer = new BlameContext('outer');
        $stack->push($outer);
        $context = new BlameContext('job');
        $stack->push($context);
        $stack->push(new BlameContext('leaked'));

        ContextUnwinder::unwindTo($stack, $context);

        $this->assertSame($outer, $stack->pop());
        $this->assertTrue($stack->isEmpty());
    }

    public function testAStackWithoutTheContextIsLeftAsItIs(): void
    {
        $stack = new BlameContextStack();
        $first = new BlameContext('first');
        $second = new BlameContext('second');
        $stack->push($first);
        $stack->push($second);

        ContextUnwinder::unwindTo($stack, new BlameContext('job'));

        $this->assertSame($second, $stack->pop());
        $this->assertSame($first, $stack->pop());
        $this->assertTrue($stack->isEmpty());
    }
}
