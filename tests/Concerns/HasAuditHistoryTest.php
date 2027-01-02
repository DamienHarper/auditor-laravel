<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Concerns;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\History\ChangeKind;
use DH\Auditor\Model\Entry;
use DH\Auditor\Reader\EntryCriteria;
use DH\AuditorLaravel\Concerns\HasAuditHistory;
use DH\AuditorLaravel\Facades\Auditor;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\Roots\RootedNote;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversTrait;

/**
 * @internal
 */
#[CoversTrait(HasAuditHistory::class)]
#[DefineEnvironment('auditPostsAndNotes')]
final class HasAuditHistoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        DB::connection('testing')->getSchemaBuilder()->create('notes', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('post_id')->nullable();
            $table->string('body');
            $table->timestamps();
        });
        $this->artisan('audit:schema:update')->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        $schema = DB::connection('testing')->getSchemaBuilder();
        foreach (['audit_root', 'notes_audit', 'posts_audit', 'notes'] as $table) {
            $schema->dropIfExists($table);
        }
        $this->dropPostTable();
        parent::tearDown();
    }

    public function testTheHistoryHoldsTheEntriesOfTheModelAndOfTheModelsIndexedUnderIt(): void
    {
        $post = Post::create(['title' => 'Post']);
        $other = Post::create(['title' => 'Other']);
        RootedNote::create(['body' => 'Note', 'post_id' => $post->id]);
        RootedNote::create(['body' => 'Elsewhere', 'post_id' => $other->id]);
        $post->update(['title' => 'Renamed']);

        $page = $post->auditHistory()->fetch(10);

        $this->assertSame(
            [[Post::class, 'update'], [RootedNote::class, 'insert'], [Post::class, 'insert']],
            \array_map(static fn (Entry $entry): array => [$entry->entity, $entry->type], $page->entries),
        );
        $this->assertFalse($page->hasMore);
        // options of the root query
        $this->assertSame(1, $post->auditHistory(['include' => [RootedNote::class]])->count());
    }

    public function testTheLastChangeOfAFieldIsRead(): void
    {
        $post = Post::create(['title' => 'First', 'body' => 'Body']);
        $post->update(['title' => 'Second']);

        $title = $post->lastAuditChange('title');
        $this->assertSame(ChangeKind::Changed, $title?->kind);
        $this->assertSame('Second', $title->getValue('title'));

        $changes = $post->lastAuditChanges(['title', 'body']);
        $this->assertSame(['title', 'body'], array_keys($changes));
        $this->assertSame(ChangeKind::Created, $changes['body']?->kind);
        $this->assertSame('Body', $changes['body']->getValue('body'));

        $this->assertNull(new Post(['title' => 'Unsaved'])->forceFill(['id' => 999])->lastAuditChange('title'));
    }

    public function testTheFacadeReadsRootsAndCriteria(): void
    {
        $post = Post::create(['title' => 'Post']);
        RootedNote::create(['body' => 'Note', 'post_id' => $post->id]);

        $this->assertSame(2, Auditor::createRootQuery(Post::class, $post->id)->count());
        $this->assertSame([Post::class, RootedNote::class], Auditor::getReadableEntities());

        $page = Auditor::find(new EntryCriteria(entities: [RootedNote::class]), 10);
        $this->assertSame([RootedNote::class], \array_map(static fn (Entry $entry): ?string => $entry->entity, $page->entries));
        $this->assertFalse($page->hasMore());
    }

    public function testAModelWithoutKeyHasNoHistory(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('The %s model has no key: save it before reading its audit history.', Post::class));

        new Post(['title' => 'Unsaved'])->auditHistory();
    }

    public function testAModelWithAnEmptyKeyHasNoHistory(): void
    {
        $this->expectException(\LogicException::class);

        new Post(['title' => 'Unsaved'])->setKeyType('string')->forceFill(['id' => ''])->lastAuditChange('title');
    }

    public function testAModelWithAnEmptyStringableKeyHasNoHistory(): void
    {
        $empty = new readonly class implements \Stringable {
            public function __toString(): string
            {
                return '';
            }
        };

        $this->expectException(\LogicException::class);

        new Post()->setKeyType('string')->setIncrementing(false)->forceFill(['id' => $empty])->auditHistory();
    }

    public function testAStringableKeyIsReadAsAString(): void
    {
        $post = Post::create(['title' => 'Post']);
        $stringable = new readonly class((string) $post->id) implements \Stringable {
            public function __construct(private string $key) {}

            public function __toString(): string
            {
                return $this->key;
            }
        };

        $this->assertSame(1, new Post()->setKeyType('string')->setIncrementing(false)->forceFill(['id' => $stringable])->auditHistory()->count());
    }

    #[DefineEnvironment('restrictPosts')]
    public function testTheViewRoleOfTheModelApplies(): void
    {
        $post = Post::create(['title' => 'Post']);

        $this->expectException(AccessDeniedException::class);

        $post->auditHistory();
    }

    protected function auditPostsAndNotes(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => [], RootedNote::class => []]);
    }

    protected function restrictPosts(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['roles' => ['view' => ['admin']]], RootedNote::class => []]);
    }
}
