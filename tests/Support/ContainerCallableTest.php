<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Support;

use DH\AuditorLaravel\Support\ContainerCallable;
use DH\AuditorLaravel\Tests\Fixtures\IgnoreDraftBody;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(ContainerCallable::class)]
final class ContainerCallableTest extends TestCase
{
    public function testItCallsTheInstanceOfTheClass(): void
    {
        $callable = new ContainerCallable(IgnoreDraftBody::class);

        $this->assertSame(['body'], $callable(new Post(['title' => 'Draft'])));
        $this->assertSame([], $callable(new Post(['title' => 'Published'])));
    }

    public function testItUsesTheBindingOfTheCurrentContainer(): void
    {
        $instance = new IgnoreDraftBody();
        $this->app->instance(IgnoreDraftBody::class, $instance);

        $this->assertSame($instance, new ContainerCallable(IgnoreDraftBody::class)->resolve());
    }

    public function testItBuildsTheClassAtEachCallUnlessTheApplicationSharesIt(): void
    {
        $callable = new ContainerCallable(IgnoreDraftBody::class);
        $this->assertNotSame($callable->resolve(), $callable->resolve());

        $this->app->scoped(IgnoreDraftBody::class);
        $this->assertSame($callable->resolve(), $callable->resolve());
    }

    public function testItUsesTheCurrentContainer(): void
    {
        $callable = new ContainerCallable(IgnoreDraftBody::class);
        // the container of another request under Octane
        Container::setInstance(clone $this->app);

        try {
            $instance = new IgnoreDraftBody();
            Container::getInstance()->instance(IgnoreDraftBody::class, $instance);
            $this->assertSame($instance, $callable->resolve());
        } finally {
            Container::setInstance($this->app);
        }
    }

    public function testItRefusesABindingThatIsNotCallable(): void
    {
        $this->app->instance(IgnoreDraftBody::class, new \stdClass());

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage(\sprintf('The container gives a stdClass for "%s", which is not callable.', IgnoreDraftBody::class));

        new ContainerCallable(IgnoreDraftBody::class)->resolve();
    }
}
