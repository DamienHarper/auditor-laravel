<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Label;

use DH\Auditor\Contract\DiffLabelResolverInterface;
use DH\AuditorLaravel\Label\DiffLabelResolverLocator;
use DH\AuditorLaravel\Tests\Fixtures\IgnoreDraftBody;
use DH\AuditorLaravel\Tests\Fixtures\Labels\AbstractLabel;
use DH\AuditorLaravel\Tests\Fixtures\Labels\TitleLabel;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Container\NotFoundExceptionInterface;

/**
 * @internal
 */
#[CoversClass(DiffLabelResolverLocator::class)]
final class DiffLabelResolverLocatorTest extends TestCase
{
    public function testItHasTheResolverClasses(): void
    {
        $this->assertTrue(new DiffLabelResolverLocator()->has(TitleLabel::class));
    }

    #[TestWith([IgnoreDraftBody::class])]
    #[TestWith(['App\Audit\Missing'])]
    #[TestWith(['config'])]
    #[TestWith([DiffLabelResolverInterface::class])]
    #[TestWith([AbstractLabel::class])]
    public function testItHasNothingElse(string $id): void
    {
        $this->assertFalse(new DiffLabelResolverLocator()->has($id));
    }

    #[TestWith([IgnoreDraftBody::class])]
    #[TestWith([AbstractLabel::class])]
    public function testItRefusesAnythingElse(string $id): void
    {
        $this->expectException(NotFoundExceptionInterface::class);
        $this->expectExceptionMessage(\sprintf('"%s" is not an instantiable DH\Auditor\Contract\DiffLabelResolverInterface.', $id));

        new DiffLabelResolverLocator()->get($id);
    }

    public function testItAutowiresAResolver(): void
    {
        $this->app->make('config')->set('auditor_test.title_prefix', '> ');

        $this->assertSame('> Hello', new DiffLabelResolverLocator()->get(TitleLabel::class)('Hello'));
    }

    public function testItGivesTheResolverBoundInTheCurrentContainer(): void
    {
        $resolver = new TitleLabel(new Repository());
        $this->app->instance(TitleLabel::class, $resolver);

        $this->assertSame($resolver, new DiffLabelResolverLocator()->get(TitleLabel::class));
    }

    public function testItBuildsAResolverOncePerContainer(): void
    {
        $locator = new DiffLabelResolverLocator();
        $first = $locator->get(TitleLabel::class);
        $this->assertSame($first, $locator->get(TitleLabel::class));

        // the container of another request under Octane
        Container::setInstance(clone $this->app);

        try {
            $this->assertNotSame($first, $locator->get(TitleLabel::class));
        } finally {
            Container::setInstance($this->app);
        }
    }
}
