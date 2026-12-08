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
use Psr\Container\ContainerExceptionInterface;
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

    public function testItHasTheInterfacesAndAbstractClassesBoundByTheApplication(): void
    {
        $this->app->bind(AbstractLabel::class, TitleLabel::class);

        $this->assertTrue(new DiffLabelResolverLocator()->has(AbstractLabel::class));
        $this->assertInstanceOf(TitleLabel::class, new DiffLabelResolverLocator()->get(AbstractLabel::class));
    }

    public function testItIgnoresABoundClassThatIsNotAResolver(): void
    {
        $this->app->bind(IgnoreDraftBody::class, static fn (): IgnoreDraftBody => new IgnoreDraftBody());

        $this->assertFalse(new DiffLabelResolverLocator()->has(IgnoreDraftBody::class));
    }

    #[TestWith([IgnoreDraftBody::class])]
    #[TestWith([AbstractLabel::class])]
    public function testItRefusesAnythingElse(string $id): void
    {
        $this->expectException(NotFoundExceptionInterface::class);
        $this->expectExceptionMessage(\sprintf('"%s" is neither an instantiable DH\Auditor\Contract\DiffLabelResolverInterface nor a bound interface or abstract class extending it.', $id));

        new DiffLabelResolverLocator()->get($id);
    }

    public function testItRefusesABindingThatIsNotAResolver(): void
    {
        $this->app->bind(AbstractLabel::class, static fn (): \stdClass => new \stdClass());

        $this->expectException(ContainerExceptionInterface::class);
        $this->expectExceptionMessage(\sprintf('The container gives a stdClass for "%s", which is not a DH\Auditor\Contract\DiffLabelResolverInterface.', AbstractLabel::class));

        new DiffLabelResolverLocator()->get(AbstractLabel::class);
    }

    public function testItAutowiresAResolver(): void
    {
        $this->app->make('config')->set('auditor_test.title_prefix', '> ');

        $this->assertSame('> Hello', new DiffLabelResolverLocator()->get(TitleLabel::class)('Hello'));
    }

    public function testItBuildsAResolverAtEachUseUnlessTheApplicationSharesIt(): void
    {
        $locator = new DiffLabelResolverLocator();
        $this->assertNotSame($locator->get(TitleLabel::class), $locator->get(TitleLabel::class));

        $this->app->scoped(TitleLabel::class);
        $this->assertSame($locator->get(TitleLabel::class), $locator->get(TitleLabel::class));
    }

    public function testItGivesTheResolverBoundInTheCurrentContainer(): void
    {
        $resolver = new TitleLabel(new Repository());
        $this->app->instance(TitleLabel::class, $resolver);
        $this->assertSame($resolver, new DiffLabelResolverLocator()->get(TitleLabel::class));

        // the container of another request under Octane
        Container::setInstance(clone $this->app);

        try {
            $other = new TitleLabel(new Repository());
            Container::getInstance()->instance(TitleLabel::class, $other);
            $this->assertSame($other, new DiffLabelResolverLocator()->get(TitleLabel::class));
        } finally {
            Container::setInstance($this->app);
        }
    }
}
