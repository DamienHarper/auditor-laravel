<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Viewer;

use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\TestCase;
use DH\AuditorLaravel\View\ViewerHelpers;
use DH\AuditorLaravel\Viewer\AuditViewerUrlGenerator;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(AuditViewerUrlGenerator::class)]
#[DefineEnvironment('enableTheViewer')]
final class AuditViewerUrlGeneratorTest extends TestCase
{
    private const string POST = 'DH-AuditorLaravel-Tests-Fixtures-Post';

    private const string TRANSACTION = '01JABCDEFGHJKMNPQRSTVWXYZ0';

    public function testEntityUrl(): void
    {
        $urls = $this->urls();
        $post = new Post();
        $post->id = 5;

        $this->assertSame('/audit/'.self::POST.'/5', $urls->generateEntityUrl($post));
        $this->assertSame('http://localhost/audit/'.self::POST.'/5', $urls->generateEntityUrl($post, absolute: true));
        $this->assertSame('/audit/'.self::POST, $urls->generateEntityUrl(Post::class));
        $this->assertSame('/audit/'.self::POST, $urls->generateEntityUrl('\\'.Post::class), 'A leading backslash is ignored.');
        $this->assertSame('/audit/'.self::POST.'?type=update&user=7', $urls->generateEntityUrl(Post::class, null, ['type' => 'update', 'user' => 7, 'field' => null, 'page' => '']), 'Empty filters are left out.');
        $this->assertSame('/audit/'.self::POST.'/5?what=update&who=7', $urls->generateEntityUrl(Post::class, 5, ['type' => 'update', 'user' => 7]), 'The history of an object names them what and who.');
        $this->assertSame('/audit/'.self::POST.'/5?what=delete', $urls->generateEntityUrl($post, null, ['type' => 'update', 'what' => 'delete']), 'An explicit what wins.');
        $this->assertSame('/audit/'.self::POST.'/9', $urls->generateEntityUrl($post, 9), 'An explicit id wins over the key of the model.');
    }

    public function testNullForAModelWithoutKeyOrNotAudited(): void
    {
        $this->assertNull($this->urls()->generateEntityUrl(new Post()));
        $this->assertNull($this->urls()->generateEntityUrl('App\Models\NotAudited'));
    }

    public function testTransactionAndUserUrls(): void
    {
        $urls = $this->urls();

        $this->assertSame('/audit/transaction/'.self::TRANSACTION, $urls->generateTransactionUrl(self::TRANSACTION));
        $this->assertSame('/audit/transaction/'.self::TRANSACTION.'?root=App%5CModels%5CPost%3A42', $urls->generateTransactionUrl(self::TRANSACTION, false, 'App\Models\Post:42'));
        $this->assertSame('http://localhost/audit/transaction/'.self::TRANSACTION, $urls->generateTransactionUrl(self::TRANSACTION, true, ''));
        $this->assertSame('/audit/user/42', $urls->generateUserUrl(42));
        $this->assertSame('http://localhost/audit/user/jane@example.com', $urls->generateUserUrl('jane@example.com', true));
    }

    public function testNullForAnEntryWithoutUserOrTransaction(): void
    {
        $this->assertNull($this->urls()->generateTransactionUrl(null));
        $this->assertNull($this->urls()->generateTransactionUrl(''));
        $this->assertNull($this->urls()->generateUserUrl(null));
        $this->assertNull($this->urls()->generateUserUrl(''));
    }

    #[DefineEnvironment('disableAuditing')]
    public function testNullWhenAuditingIsDisabled(): void
    {
        $this->assertNull($this->urls()->generateEntityUrl(Post::class));
        $this->assertNull($this->urls()->generateTransactionUrl(self::TRANSACTION));
        $this->assertNull($this->urls()->generateUserUrl(42));
    }

    #[DefineEnvironment('disableTheViewer')]
    public function testNullWhenTheViewerIsDisabled(): void
    {
        $this->assertNull($this->urls()->generateEntityUrl(Post::class));
        $this->assertNull($this->urls()->generateTransactionUrl(self::TRANSACTION));
        $this->assertNull($this->urls()->generateUserUrl(42));
    }

    public function testTheViewerHelpersGiveTheSameUrls(): void
    {
        $helpers = $this->app->make(ViewerHelpers::class);

        $this->assertSame('/audit/'.self::POST.'/5', $helpers->entityUrl(Post::class, 5));
        $this->assertSame('/audit/transaction/'.self::TRANSACTION.'?root=x', $helpers->transactionUrl(self::TRANSACTION, root: 'x'));
        $this->assertSame('http://localhost/audit/user/42', $helpers->userUrl(42, true));
    }

    protected function enableTheViewer(Application $app): void
    {
        $app['config']->set('auditor.viewer', ['enabled' => true, 'middleware' => []]);
        $app['config']->set('auditor.entities', [Post::class => []]);
    }

    protected function disableAuditing(Application $app): void
    {
        $app['config']->set('auditor.enabled', false);
    }

    protected function disableTheViewer(Application $app): void
    {
        $app['config']->set('auditor.viewer.enabled', false);
    }

    private function urls(): AuditViewerUrlGenerator
    {
        return $this->app->make(AuditViewerUrlGenerator::class);
    }
}
