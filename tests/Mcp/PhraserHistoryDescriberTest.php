<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Mcp;

use DH\Auditor\History\HistoryGrouper;
use DH\Auditor\History\HistoryItem;
use DH\Auditor\Mcp\Options;
use DH\Auditor\Model\Entry;
use DH\AuditorLaravel\History\HistoryPhraser;
use DH\AuditorLaravel\Mcp\PhraserHistoryDescriber;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(PhraserHistoryDescriber::class)]
final class PhraserHistoryDescriberTest extends TestCase
{
    public function testLineWithThePhraseOfTheViewer(): void
    {
        $phraser = $this->app->make(HistoryPhraser::class);
        $item = $this->item();

        $line = new PhraserHistoryDescriber($phraser, new Options())->describe($item);

        $this->assertSame('2026-12-01 10:00:00 UTC · alice · '.$phraser->phrase($item), $line);
        $this->assertStringContainsString('Hello world', $line);
    }

    public function testHiddenUserNames(): void
    {
        $line = new PhraserHistoryDescriber($this->app->make(HistoryPhraser::class), new Options(exposeUsername: false))->describe($this->item());

        $this->assertStringStartsWith('2026-12-01 10:00:00 UTC · user #7 · ', $line);
        $this->assertStringNotContainsString('alice', $line);
    }

    public function testWithoutUserTheOriginIsTold(): void
    {
        $line = new PhraserHistoryDescriber($this->app->make(HistoryPhraser::class), new Options(exposeUsername: false))->describe($this->item(null));

        $this->assertStringStartsWith('2026-12-01 10:00:00 UTC · System · ', $line);
    }

    public function testTheAgentIsToldWithoutTheNameOfItsUser(): void
    {
        $line = new PhraserHistoryDescriber($this->app->make(HistoryPhraser::class), new Options(exposeUsername: false))->describe($this->item(blame: ['username' => 'alice', 'via' => ['type' => 'agent', 'label' => 'support']]));

        $this->assertStringStartsWith('2026-12-01 10:00:00 UTC · Agent “support” (for user #7) · ', $line);
    }

    /**
     * @param array<string, mixed> $blame
     */
    private function item(?string $userId = '7', array $blame = ['username' => 'alice']): HistoryItem
    {
        $entry = Entry::fromArray([
            'id' => 1,
            'schema_version' => 2,
            'type' => 'update',
            'object_id' => '1',
            'transaction_id' => 'T1',
            'diffs' => json_encode(['source' => ['id' => '1', 'class' => Post::class, 'label' => 'Post #1', 'table' => 'posts'], 'changes' => ['title' => ['old' => 'Hello', 'new' => 'Hello world']]], JSON_THROW_ON_ERROR),
            'blame_id' => $userId,
            'blame' => null === $userId ? null : json_encode($blame, JSON_THROW_ON_ERROR),
            'created_at' => new \DateTimeImmutable('2026-12-01 10:00:00', new \DateTimeZone('UTC')),
            'entity' => Post::class,
        ]);

        return new HistoryGrouper()->group([$entry])[0];
    }
}
