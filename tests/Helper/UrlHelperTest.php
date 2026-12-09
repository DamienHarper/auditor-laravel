<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Helper;

use DH\AuditorLaravel\Helper\UrlHelper;
use DH\AuditorLaravel\Tests\Fixtures\Post as Author;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class UrlHelperTest extends TestCase
{
    public function testParamToNamespace(): void
    {
        $this->assertSame(Author::class, UrlHelper::paramToNamespace('DH-AuditorLaravel-Tests-Fixtures-Post'), 'AuditHelper::paramToNamespace() is ok.');
    }

    public function testNamespaceToParam(): void
    {
        $this->assertSame('DH-AuditorLaravel-Tests-Fixtures-Post', UrlHelper::namespaceToParam(Author::class), 'AuditHelper::namespaceToParam() is ok.');
    }
}
