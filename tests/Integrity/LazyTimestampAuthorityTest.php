<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Integrity;

use DH\Auditor\Exception\TimestampException;
use DH\AuditorLaravel\Integrity\LazyTimestampAuthority;
use DH\AuditorLaravel\Tests\Fixtures\Integrity\FakeTimestampAuthority;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(LazyTimestampAuthority::class)]
final class LazyTimestampAuthorityTest extends TestCase
{
    public function testTheAuthorityIsBuiltOnceAtItsFirstUse(): void
    {
        $built = 0;
        $lazy = new LazyTimestampAuthority(static function () use (&$built): FakeTimestampAuthority {
            ++$built;

            return new FakeTimestampAuthority('main');
        }, 'main');
        $this->assertSame(0, $built);

        $this->assertSame('main', $lazy->getName());
        $timestamp = $lazy->timestamp(str_repeat('a', 64));
        $this->assertSame('main', $timestamp->authority);
        $authority = $lazy->authority();
        $this->assertInstanceOf(FakeTimestampAuthority::class, $authority);
        $this->assertSame([str_repeat('a', 64)], $authority->hashes);
        $this->assertSame(1, $built);
    }

    public function testAnAuthorityThatCannotBeBuiltFailsAsAnAuthority(): void
    {
        $failure = new \RuntimeException('No PSR-18 client.');
        $lazy = new LazyTimestampAuthority(static fn (): never => throw $failure, 'tsa.example');

        foreach ([$lazy->getName(...), static fn (): mixed => $lazy->timestamp(str_repeat('a', 64))] as $use) {
            try {
                $use();
                $this->fail('An authority that cannot be built fails as an authority.');
            } catch (TimestampException $timestampException) {
                $this->assertSame('The timestamp authority "tsa.example" could not be built: No PSR-18 client.', $timestampException->getMessage());
                $this->assertSame($failure, $timestampException->getPrevious());
            }
        }
    }
}
