<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Label;

use DH\AuditorLaravel\Label\DiffLabelResolverLocator;
use DH\AuditorLaravel\Tests\Fixtures\IgnoreDraftBody;
use DH\AuditorLaravel\Tests\Fixtures\Labels\TitleLabel;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Config\Repository;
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
    public function testItHasNothingElse(string $id): void
    {
        $this->assertFalse(new DiffLabelResolverLocator()->has($id));
    }

    public function testItRefusesAnythingElse(): void
    {
        $this->expectException(NotFoundExceptionInterface::class);
        $this->expectExceptionMessage(\sprintf('"%s" is not a DH\Auditor\Contract\DiffLabelResolverInterface.', IgnoreDraftBody::class));

        new DiffLabelResolverLocator()->get(IgnoreDraftBody::class);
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
}
