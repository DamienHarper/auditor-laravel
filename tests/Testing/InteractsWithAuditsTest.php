<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Testing;

use DH\Auditor\Model\Entry;
use DH\AuditorLaravel\Testing\InteractsWithAudits;
use DH\AuditorLaravel\Tests\Fixtures\JsonPost;
use DH\AuditorLaravel\Tests\Fixtures\Labels\LabelledPost;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\ReadScope\VisiblePostScope;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversTrait;

/**
 * @internal
 */
#[CoversTrait(InteractsWithAudits::class)]
#[DefineEnvironment('auditPosts')]
final class InteractsWithAuditsTest extends TestCase
{
    use InteractsWithAudits;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        $this->artisan('audit:schema:update')->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        DB::connection('testing')->getSchemaBuilder()->dropIfExists('posts_audit');
        $this->dropPostTable();
        parent::tearDown();
    }

    public function testTheEntriesAreReadMostRecentFirst(): void
    {
        $post = Post::create(['title' => 'First']);
        $other = Post::create(['title' => 'Other']);
        $post->update(['title' => 'Second']);
        $post->delete();

        $entries = $this->getAuditEntries(Post::class);
        $this->assertSame(
            [['remove', (string) $post->id], ['update', (string) $post->id], ['insert', (string) $other->id], ['insert', (string) $post->id]],
            \array_map(static fn (Entry $entry): array => [$entry->type, $entry->objectId], $entries),
        );
        $this->assertSame(Post::class, $entries[0]->entity);

        $this->assertSame(['remove', 'update', 'insert'], \array_map(static fn (Entry $entry): string => $entry->type, $this->getAuditEntries($post)));
        $this->assertSame(['remove', 'update', 'insert'], \array_map(static fn (Entry $entry): string => $entry->type, $this->getAuditEntries(Post::class, $post->id)));
        $this->assertSame(['remove', 'update', 'insert'], \array_map(static fn (Entry $entry): string => $entry->type, $this->getAuditEntries('\\'.Post::class, (string) $post->id)));
        $this->assertCount(2, $this->getAuditEntries(Post::class, type: 'insert'));
        $this->assertCount(1, $this->getAuditEntries($post, type: 'update'));
    }

    public function testTheEntriesAreOrderedByDateThenId(): void
    {
        $post = Post::create(['title' => 'First']);
        $entry = (array) DB::connection('testing')->table('posts_audit')->first();
        unset($entry['id']);
        // ids do not follow the dates: the oldest entry has the highest id, two entries share a date
        DB::connection('testing')->table('posts_audit')->insert([
            ['type' => 'update', 'created_at' => '2999-01-01 00:00:00.000000'] + $entry,
            ['type' => 'remove', 'created_at' => '2999-01-01 00:00:00.000000'] + $entry,
            ['type' => 'associate', 'created_at' => '2000-01-01 00:00:00.000000'] + $entry,
        ]);

        $this->assertSame(['remove', 'update', 'insert', 'associate'], \array_map(static fn (Entry $entry): string => $entry->type, $this->getAuditEntries($post)));
    }

    public function testTheEntriesAreCounted(): void
    {
        $post = Post::create(['title' => 'First']);
        Post::create(['title' => 'Other']);
        $post->update(['title' => 'Second']);

        $this->assertAuditCount(3, Post::class);
        $this->assertAuditCount(2, $post);
        $this->assertAuditCount(2, Post::class, $post->id);
        $this->assertAuditCount(1, $post, type: 'update');
        $this->assertAuditCount(2, Post::class, type: 'insert');

        $this->assertFailsWith(\sprintf('3 audit entries of "%s" #%s of type "update".', Post::class, $post->id), fn () => $this->assertAuditCount(3, $post, type: 'update'));
        $this->assertFailsWith(\sprintf('0 audit entries of "%s".', Post::class), fn () => $this->assertAuditCount(0, Post::class));
        $this->assertFailsWith('Custom message', fn () => $this->assertAuditCount(0, $post, message: 'Custom message'));
    }

    public function testTheLastChangeOfAFieldIsAsserted(): void
    {
        $post = Post::create(['title' => 'First', 'body' => 'Body']);
        $post->update(['title' => 'Second']);
        $post->update(['body' => 'Other body']);

        // the last entry that changed the field, not the last entry
        $this->assertAuditFieldChanged($post, 'title', 'First', 'Second');
        $this->assertAuditFieldChanged(Post::class, 'title', 'First', 'Second', id: $post->id);
        $this->assertAuditFieldChanged(Post::class, 'body', 'Body', 'Other body', (string) $post->id);

        $this->assertFailsWith(\sprintf('Last change of "title" of "%s" #%s.', Post::class, $post->id), fn () => $this->assertAuditFieldChanged($post, 'title', 'First', 'Third'));
        $this->assertFailsWith(\sprintf('Last change of "title" of "%s" #%s.', Post::class, $post->id), fn () => $this->assertAuditFieldChanged($post, 'title', 'Zero', 'Second'));
        // strict comparison
        $this->assertFailsWith('Last change of "title"', fn () => $this->assertAuditFieldChanged($post, 'title', 'First', null));
        $this->assertFailsWith(\sprintf('No audit entry of "%s" #%s changed "missing".', Post::class, $post->id), fn () => $this->assertAuditFieldChanged($post, 'missing', null, 'x'));
        $this->assertFailsWith(\sprintf('No audit entry of "%s" #999 changed "title".', Post::class), fn () => $this->assertAuditFieldChanged(Post::class, 'title', 'First', 'Second', id: 999));
        $this->assertFailsWith('Custom message', fn () => $this->assertAuditFieldChanged($post, 'title', 'First', 'Third', message: 'Custom message'));
        $this->assertFailsWith('Custom message', fn () => $this->assertAuditFieldChanged($post, 'missing', null, 'x', message: 'Custom message'));
    }

    public function testTheInsertOfAFieldIsAsserted(): void
    {
        $post = Post::create(['title' => 'First']);

        $this->assertAuditFieldChanged($post, 'title', null, 'First');
    }

    #[DefineEnvironment('auditLabelledPosts')]
    public function testTheValuesAreComparedAsStoredWithTheirKeysInAnyOrder(): void
    {
        $post = LabelledPost::create(['title' => 'First']);
        $post->update(['title' => 'Second']);

        $this->assertAuditFieldChanged(
            $post,
            'title',
            ['value' => 'First', 'label' => 'Title: First'],
            ['label' => 'Title: Second', 'value' => 'Second'],
        );
        $this->assertFailsWith('Last change of "title"', fn () => $this->assertAuditFieldChanged($post, 'title', 'First', 'Second'));
    }

    #[DefineEnvironment('auditJsonPosts')]
    public function testADeepDiffHasNoOldAndNewValues(): void
    {
        $post = JsonPost::create(['title' => 'First', 'body' => ['a' => 1, 'b' => 2]]);
        $post->update(['body' => ['a' => 1, 'b' => 3]]);

        $this->assertTrue($this->getAuditEntries($post, type: 'update')[0]->isDeepDiff('body'));
        $this->assertFailsWith(
            \sprintf('The last change of "body" of "%s" #%s is a JSON deep diff, without old and new values: read it with getAuditEntries().', JsonPost::class, $post->id),
            fn () => $this->assertAuditFieldChanged($post, 'body', ['a' => 1, 'b' => 2], ['a' => 1, 'b' => 3]),
        );
        $this->assertFailsWith('Custom message', fn () => $this->assertAuditFieldChanged($post, 'body', null, null, message: 'Custom message'));
    }

    public function testTheAssociationsAndTheChangesWithoutValuesAreNotFieldChanges(): void
    {
        $post = Post::create(['title' => 'First']);
        $entry = (array) DB::connection('testing')->table('posts_audit')->first();
        unset($entry['id']);
        $source = ['id' => (string) $post->id, 'class' => Post::class, 'label' => 'Post', 'table' => 'posts'];
        // an association has no "changes": its keys are not fields
        DB::connection('testing')->table('posts_audit')->insert(['type' => 'associate', 'created_at' => '2999-01-01 00:00:00.000000', 'diffs' => json_encode([
            'source' => $source,
            'target' => ['id' => '1', 'class' => Post::class, 'label' => 'Tag', 'table' => 'tags'],
            'is_owning_side' => true,
            'join_table' => 'post_tag',
        ], JSON_THROW_ON_ERROR)] + $entry);

        $this->assertFailsWith(\sprintf('No audit entry of "%s" #%s changed "target".', Post::class, $post->id), fn () => $this->assertAuditFieldChanged($post, 'target', null, null));

        DB::connection('testing')->table('posts_audit')->insert(['type' => 'update', 'created_at' => '2999-01-02 00:00:00.000000', 'diffs' => json_encode([
            'source' => $source,
            'changes' => ['title' => ['new' => 'Second'], 'body' => ['old' => 'Body']],
        ], JSON_THROW_ON_ERROR)] + $entry);

        $this->assertFailsWith(\sprintf('The last change of "title" of "%s" #%s has no old and new values.', Post::class, $post->id), fn () => $this->assertAuditFieldChanged($post, 'title', 'First', 'Second'));
        $this->assertFailsWith(\sprintf('The last change of "body" of "%s" #%s has no old and new values.', Post::class, $post->id), fn () => $this->assertAuditFieldChanged($post, 'body', 'Body', null));
        $this->assertFailsWith('Custom message', fn () => $this->assertAuditFieldChanged($post, 'title', 'First', 'Second', message: 'Custom message'));
    }

    #[DefineEnvironment('snapshotPostsOnRemove')]
    public function testRemovalsAndSnapshotsAreNotFieldChanges(): void
    {
        $post = Post::create(['title' => 'First']);
        $post->update(['title' => 'Second']);
        $post->delete();
        $this->assertSame(['new' => null, 'old' => 'Second'], $this->getAuditEntries($post, type: 'remove')[0]->getDiffs()['title'] ?? null);

        $this->assertAuditFieldChanged($post, 'title', 'First', 'Second');

        $entry = (array) DB::connection('testing')->table('posts_audit')->first();
        unset($entry['id']);
        DB::connection('testing')->table('posts_audit')->insert(['created_at' => '2999-01-01 00:00:00.000000', 'diffs' => json_encode([
            'source' => ['id' => (string) $post->id, 'class' => Post::class, 'label' => 'Post', 'table' => 'posts'],
            'changes' => ['title' => ['old' => null, 'new' => 'Snapshot']],
            'snapshot' => true,
        ], JSON_THROW_ON_ERROR)] + $entry);
        $this->assertTrue($this->getAuditEntries($post)[0]->isSnapshot());

        $this->assertAuditFieldChanged($post, 'title', 'First', 'Second');
    }

    public function testAnUnknownTypeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown audit entry type "delete": use one of "insert", "update", "remove", "associate", "dissociate".');

        $this->assertAuditCount(0, Post::class, type: 'delete');
    }

    public function testTheKeysOfNestedArraysAreComparedInAnyOrder(): void
    {
        $post = Post::create(['title' => 'First']);
        $entry = (array) DB::connection('testing')->table('posts_audit')->first();
        unset($entry['id']);
        DB::connection('testing')->table('posts_audit')->insert(['type' => 'update', 'created_at' => '2999-01-01 00:00:00.000000', 'diffs' => json_encode([
            'source' => ['id' => (string) $post->id, 'class' => Post::class, 'label' => 'Post', 'table' => 'posts'],
            'changes' => ['body' => ['old' => null, 'new' => ['b' => ['y' => 2, 'x' => 1], 'a' => [3, 4]]]],
        ], JSON_THROW_ON_ERROR)] + $entry);

        $this->assertAuditFieldChanged($post, 'body', null, ['b' => ['y' => 2, 'x' => 1], 'a' => [3, 4]]);
        // lists keep their order
        $this->assertFailsWith('Last change of "body"', fn () => $this->assertAuditFieldChanged($post, 'body', null, ['a' => [4, 3], 'b' => ['x' => 1, 'y' => 2]]));
    }

    #[DefineEnvironment('restrictAndScopePosts')]
    public function testTheEntriesAreReadWithoutRolesNorReadScope(): void
    {
        $first = Post::create(['title' => 'First']);
        $second = Post::create(['title' => 'Second']);
        $this->app->make('config')->set('audit_test.visible_post', $first->id);

        $this->assertAuditCount(2, Post::class);
        $this->assertAuditCount(1, $second);
        $this->assertAuditFieldChanged($second, 'title', null, 'Second');
    }

    public function testAModelThatIsNotAuditedFails(): void
    {
        $this->assertFailsWith(\sprintf('"%s" is not audited, or has no audit table.', User::class), fn (): array => $this->getAuditEntries(User::class));
        $this->assertFailsWith(\sprintf('"%s" is not audited, or has no audit table.', LabelledPost::class), fn () => $this->assertAuditCount(0, LabelledPost::class));
    }

    public function testAModelWithoutKeyFails(): void
    {
        $this->assertFailsWith(\sprintf('The %s model has no key: save it before asserting on its audit entries.', Post::class), fn () => $this->assertAuditCount(0, new Post(['title' => 'Unsaved'])));
    }

    public function testAModelWithAnEmptyKeyFails(): void
    {
        $post = new Post(['title' => 'Unsaved'])->setKeyType('string')->forceFill(['id' => '']);

        $this->assertFailsWith(\sprintf('The %s model has no key: save it before asserting on its audit entries.', Post::class), fn (): array => $this->getAuditEntries($post));
    }

    public function testAStringableKeyIsReadAsAString(): void
    {
        $post = Post::create(['title' => 'First']);
        $stringable = new readonly class((string) $post->id) implements \Stringable {
            public function __construct(private string $key) {}

            public function __toString(): string
            {
                return $this->key;
            }
        };

        $this->assertCount(1, $this->getAuditEntries(new Post()->setKeyType('string')->setIncrementing(false)->forceFill(['id' => $stringable])));
    }

    public function testAModelAndAKeyCannotBeGivenTogether(): void
    {
        $post = Post::create(['title' => 'First']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Give a %s model or its class and key, not both: the key is read from the model.', Post::class));

        $this->getAuditEntries($post, $post->id);
    }

    public function testTheFieldChangeOfAClassNeedsAKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('assertAuditFieldChanged() needs the key of the %s object: give the model, or its key in $id.', Post::class));

        $this->assertAuditFieldChanged(Post::class, 'title', null, 'First');
    }

    protected function auditPosts(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => []]);
    }

    protected function auditLabelledPosts(Application $app): void
    {
        $app['config']->set('auditor.entities', [LabelledPost::class => []]);
    }

    protected function auditJsonPosts(Application $app): void
    {
        $app['config']->set('auditor.entities', [JsonPost::class => []]);
    }

    protected function snapshotPostsOnRemove(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => []]);
        $app['config']->set('auditor.full_snapshot_on_remove', true);
    }

    protected function restrictAndScopePosts(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['roles' => ['view' => ['admin']]]]);
        $app['config']->set('auditor.read_scope', VisiblePostScope::class);
    }

    /**
     * @param \Closure(): mixed $assertion
     */
    private function assertFailsWith(string $message, \Closure $assertion): void
    {
        try {
            $assertion();
        } catch (AssertionFailedError $assertionFailedError) {
            $this->assertStringContainsString($message, $assertionFailedError->getMessage());

            return;
        }

        $this->fail('The assertion did not fail.');
    }
}
