<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Debugbar;

use DH\Auditor\Auditor;
use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\DirectQueryOutcome;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\AuditorLaravel\Debugbar\Outcome;
use DH\AuditorLaravel\Debugbar\RecordedWrite;
use DH\AuditorLaravel\Debugbar\WriteRecorder;
use DH\AuditorLaravel\Tests\Fixtures\Diagnostic\Article;
use DH\AuditorLaravel\Tests\Fixtures\Diagnostic\ArticleTag;
use DH\AuditorLaravel\Tests\Fixtures\Diagnostic\Remark;
use DH\AuditorLaravel\Tests\Fixtures\Diagnostic\Tag;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(WriteRecorder::class)]
#[CoversClass(RecordedWrite::class)]
final class WriteRecorderTest extends TestCase
{
    use DiagnosticSchemaTrait;

    private WriteRecorder $recorder;

    private Article $article;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTables();
        $this->article = Article::create(['title' => 'First']);
        Tag::create(['name' => 'php']);
        Tag::create(['name' => 'sql']);

        $this->recorder = new WriteRecorder();
        Event::listen(QueryExecuted::class, $this->recorder->onQuery(...));
        Event::listen(TransactionCommitted::class, $this->recorder->onCommit(...));
        Event::listen(TransactionRolledBack::class, $this->recorder->onRollBack(...));
        Event::listen(LifecycleEvent::class, $this->recorder->onEntry(...));
        Event::listen(DirectQueryEvent::class, $this->recorder->onDirectQuery(...));
    }

    public function testAuditedChangesAreMatchedWithTheirEntry(): void
    {
        $article = Article::create(['title' => 'Second']);
        $line = __LINE__ - 1;
        $article->update(['title' => 'Changed', 'views' => 2]);
        $article->increment('id', 0, ['title' => 'Again']);
        $article->delete();
        $article->restore();
        $article->forceDelete();

        $writes = $this->recorder->writes();
        $this->assertSame(
            ['insert', 'update', 'update', 'remove', 'update', 'remove'],
            \array_map(static fn (RecordedWrite $write): string => $write->type, $writes),
        );
        foreach ($writes as $write) {
            $this->assertSame(Outcome::Audited, $write->outcome);
            $this->assertSame(Article::class, $write->subject);
            $this->assertSame('2', $write->id());
            $this->assertSame(__FILE__, $write->file);
            $this->assertNull($write->sql);
        }

        $this->assertSame($line, $writes[0]->line);
        $this->assertContains('title', $writes[1]->fields);
        $this->assertNotContains('views', $writes[1]->fields);
    }

    public function testTheKeyOfAnAuditedChangeIsTheOneOfItsEntry(): void
    {
        $this->article->update(['title' => 'Changed']);
        $this->article->id = 99;

        $this->assertSame('1', $this->recorder->writes()[0]->id());
    }

    public function testMutedEventsAreSuspicious(): void
    {
        $this->article->title = 'Quiet';
        $this->article->saveQuietly();
        Article::withoutEvents(fn (): ?bool => $this->article->delete());
        $this->travel(1)->minutes();
        Article::withoutEvents(fn (): bool => $this->article->touch());

        [$save, $delete, $touch] = $this->recorder->writes();
        $this->assertMissing($save, 'update', Article::class, 'the events of the models are muted');
        $this->assertContains('title', $save->fields);
        $this->assertMissing($delete, 'remove', Article::class, 'the events of the models are muted');
        $this->assertSame(['updated_at'], $touch->fields);
    }

    public function testQueriesOfTheTablesOfTheAuditedModelsAreSuspicious(): void
    {
        Article::query()->where('id', 1)->update(['title' => 'Query']);
        DB::table('articles')->where('id', 1)->increment('views');
        DB::delete('DELETE FROM articles WHERE id = ?', [1]);
        DB::table('tags')->update(['name' => 'x']);
        DB::table('articles')->count();
        DB::pretend(static fn (): int => DB::table('articles')->delete());

        $writes = $this->recorder->writes();
        $this->assertCount(3, $writes);
        $this->assertMissing($writes[0], 'UPDATE', Article::class, 'a query fires no model event');
        $this->assertMissing($writes[1], 'UPDATE', Article::class, 'a query fires no model event');
        $this->assertMissing($writes[2], 'DELETE', Article::class, 'a query fires no model event');
        $this->assertSame('DELETE FROM articles WHERE id = ?', $writes[2]->sql);
        $this->assertSame(__FILE__, $writes[2]->file);
    }

    /**
     * The query of a listener or of a model method is not the write of the model that calls it.
     */
    public function testAQueryRunByAListenerOfTheModelIsAQuery(): void
    {
        Article::updating(static function (): void {
            DB::table('articles')->update(['views' => 5]);
        });
        $this->article->update(['title' => 'Changed']);

        $writes = $this->recorder->writes();
        $this->assertCount(2, $writes);
        $this->assertMissing($writes[0], 'UPDATE', Article::class, 'a query fires no model event');
        $this->assertSame(Outcome::Audited, $writes[1]->outcome);
    }

    public function testAnIncrementWithoutModelIsAQuery(): void
    {
        new Article()->increment('views');

        [$write] = $this->recorder->writes();
        $this->assertMissing($write, 'UPDATE', Article::class, 'a query fires no model event');
    }

    /**
     * A listener that is not in the code of the application: the call stack goes on to the model.
     */
    public function testAQueryOnAnotherTableIsNotTheWriteOfTheModel(): void
    {
        Article::updating(DB::table('remarks')->truncate(...));
        $this->article->update(['title' => 'Changed']);

        $writes = $this->recorder->writes();
        $this->assertCount(2, $writes);
        $this->assertMissing($writes[0], 'DELETE', Remark::class, 'a query fires no model event');
        $this->assertSame(Outcome::Audited, $writes[1]->outcome);
    }

    public function testAQueryOnTheRelatedModelsIsNotAWriteOfTheRelation(): void
    {
        $this->article->plainTags()->update(['name' => 'x']);
        $this->assertSame([], $this->recorder->writes());

        // The audited models are read again for each request
        $this->recorder->reset();
        $this->app->make(EloquentProvider::class)->getConfiguration()->setEntities([Tag::class => ['enabled' => true]]);
        $this->article->plainTags()->update(['name' => 'y']);
        $this->assertMissing($this->recorder->writes()[0], 'UPDATE', Tag::class, 'a query fires no model event');
    }

    public function testChoicesOfTheConfigurationAreExplained(): void
    {
        Tag::create(['name' => 'new']);
        $this->travel(1)->minutes();
        $this->article->update(['views' => 3]);
        $this->travel(1)->minutes();
        $this->article->touch();

        [$tag, $article, $touched] = $this->recorder->writes();
        $this->assertNotAudited($tag, 'insert', Tag::class, 'the model is not one of the audited models');
        $this->assertNotAudited($article, 'update', Article::class, 'none of the changed fields is audited');
        $this->assertSame(['views'], $article->fields);
        $this->assertSame(Outcome::Audited, $touched->outcome);
    }

    public function testDisabledAuditing(): void
    {
        $this->app->make(Auditor::class)->getProvider(EloquentProvider::class)->getConfiguration()->disableAuditFor(Article::class);
        $this->article->update(['title' => 'Changed']);
        DB::table('articles')->update(['title' => 'Changed']);

        $writes = $this->recorder->writes();
        $this->assertCount(1, $writes);
        $this->assertNotAudited($writes[0], 'update', Article::class, 'auditing is disabled for the model');
    }

    public function testRelationsWithAPivotClass(): void
    {
        $this->article->tags()->attach([1, 2]);
        $this->article->tags()->updateExistingPivot(1, ['position' => 4]);
        $this->article->tags()->detach(1);

        $writes = $this->recorder->writes();
        $this->assertSame(
            ['associate', 'associate', 'update', 'dissociate'],
            \array_map(static fn (RecordedWrite $write): string => $write->type, $writes),
        );
        $this->assertSame(Outcome::Audited, $writes[0]->outcome);
        $this->assertSame(['tags'], $writes[0]->fields);
        $this->assertMissing($writes[2], 'update', ArticleTag::class, 'the extra columns of a pivot are never audited');
        $this->assertSame(Outcome::Audited, $writes[3]->outcome);
    }

    public function testRelationsWithoutPivotClass(): void
    {
        $this->article->plainTags()->attach(1);
        $this->article->plainTags()->sync([2]);
        $this->article->hiddenTags()->detach();

        $writes = $this->recorder->writes();
        $this->assertCount(4, $writes);
        foreach (['INSERT', 'DELETE', 'INSERT'] as $i => $type) {
            $this->assertMissing($writes[$i], $type, Article::class.'::plainTags()', 'the relation has no pivot class: add ->using()');
        }

        $this->assertNotAudited($writes[3], 'DELETE', Article::class.'::hiddenTags()', 'the relation is ignored');
    }

    public function testPivotsWithoutEvents(): void
    {
        ArticleTag::withoutEvents(fn () => $this->article->tags()->attach(1));
        new ArticleTag()->forceFill(['article_id' => 1, 'tag_id' => 2])->save();

        [$muted, $alone] = $this->recorder->writes();
        $this->assertMissing($muted, 'associate', Article::class, 'the events of the models are muted');
        $this->assertNotAudited($alone, 'insert', ArticleTag::class, 'a pivot is only audited through attach()');
    }

    public function testPivotsOfAModelThatIsNotAudited(): void
    {
        $this->app->make(Auditor::class)->getProvider(EloquentProvider::class)->getConfiguration()->disableAuditFor(Article::class);
        $this->article->tags()->attach(1);
        $this->article->plainTags()->attach(1);

        [$pivot, $plain] = $this->recorder->writes();
        $this->assertNotAudited($pivot, 'associate', Article::class, 'auditing is disabled for the model');
        $this->assertNotAudited($plain, 'INSERT', Article::class.'::plainTags()', 'auditing is disabled for the model');
    }

    public function testAnIgnoredRelationWithAPivotClass(): void
    {
        $this->app->make(EloquentProvider::class)->getConfiguration()->setEntities([Article::class => ['ignored_columns' => ['tags']]]);
        $this->article->tags()->attach(1);

        [$write] = $this->recorder->writes();
        $this->assertNotAudited($write, 'associate', Article::class, 'the relation is ignored');
        $this->assertSame(['tags'], $write->fields);
    }

    public function testAnObserverOfThePivotThatReturnsFalseHidesTheChange(): void
    {
        ArticleTag::created(static fn (): bool => false);
        $this->article->tags()->attach(1);

        [$write] = $this->recorder->writes();
        $this->assertMissing($write, 'associate', Article::class, 'no audit entry was written');
    }

    /**
     * The entry is dispatched before it is written.
     */
    public function testAnEntryThatCannotBeWrittenRollsTheChangeBack(): void
    {
        Schema::drop('articles_audit');

        try {
            DB::transaction(fn (): bool => $this->article->update(['title' => 'Changed']));
            $this->fail('The entry has no table.');
        } catch (\PDOException|QueryException) {
        }

        $update = array_find($this->recorder->writes(), static fn (RecordedWrite $write): bool => 'update' === $write->type);
        $this->assertInstanceOf(RecordedWrite::class, $update);
        $this->assertNotAudited($update, 'update', Article::class, 'its transaction was rolled back');
    }

    public function testAnInsertThatInsertsNothing(): void
    {
        Schema::table('articles', static fn (Blueprint $table) => $table->unique('title'));
        new Article(['title' => 'First'])->saveOrIgnore();
        new Article(['title' => 'Second'])->saveOrIgnore();

        [$ignored, $inserted] = $this->recorder->writes();
        $this->assertNotAudited($ignored, 'insert', Article::class, 'the row already existed');
        $this->assertSame(Outcome::Audited, $inserted->outcome);
    }

    public function testTouchedModels(): void
    {
        Remark::create(['article_id' => 1, 'body' => 'Nice']);

        $writes = $this->recorder->writes();
        $this->assertCount(2, $writes);
        $this->assertSame(Remark::class, $writes[0]->subject);
        $this->assertSame(Outcome::Audited, $writes[0]->outcome);
        $this->assertNotAudited($writes[1], 'UPDATE', Article::class, 'Laravel updates the timestamps of a touched model');
    }

    public function testChangesOfATransaction(): void
    {
        DB::beginTransaction();
        DB::transaction(fn (): bool => $this->article->update(['title' => 'Kept']));
        DB::beginTransaction();
        Article::create(['title' => 'Rolled back']);
        $this->article->update(['title' => 'Rolled back']);
        DB::rollBack();
        $this->article->update(['title' => 'Last']);
        DB::commit();

        [$kept, $rolledBack, $sameArticle, $last] = $this->recorder->writes();
        $this->assertSame(Outcome::Audited, $kept->outcome);
        $this->assertSame(Outcome::Audited, $last->outcome);
        $this->assertNotAudited($sameArticle, 'update', Article::class, 'its transaction was rolled back');
        $this->assertNotAudited($rolledBack, 'insert', Article::class, 'its transaction was rolled back');
    }

    public function testChangesOfATransactionLeftOpen(): void
    {
        DB::beginTransaction();
        $this->article->update(['title' => 'Open']);

        [$write] = $this->recorder->writes();
        $this->assertNotAudited($write, 'update', Article::class, 'its transaction is not committed yet');
        DB::rollBack();
    }

    public function testAnObserverThatReturnsFalseHidesTheChange(): void
    {
        Article::updated(static fn (Article $article): ?bool => 1 === $article->id ? false : null);
        $other = Article::create(['title' => 'Other']);
        $this->recorder->reset();
        $this->article->update(['title' => 'Hidden']);
        DB::transaction(fn (): bool => $this->article->update(['title' => 'Hidden too']));

        $other->update(['title' => 'Seen']);
        $this->article->delete();

        $writes = $this->recorder->writes();
        $this->assertCount(4, $writes);
        $this->assertMissing($writes[0], 'update', Article::class, 'no audit entry was written');
        $this->assertMissing($writes[1], 'update', Article::class, 'no audit entry was written');
        $this->assertSame([Outcome::Audited, Outcome::Audited], [$writes[2]->outcome, $writes[3]->outcome]);
    }

    public function testTheNumberOfWritesIsLimited(): void
    {
        for ($i = 0; $i < WriteRecorder::LIMIT + 2; ++$i) {
            $i % 2 ? DB::table('articles')->update(['views' => $i]) : Article::create(['title' => 'x']);
        }

        $this->assertCount(WriteRecorder::LIMIT, $this->recorder->writes());
        $this->assertSame(2, $this->recorder->leftOut());

        $this->recorder->reset();
        $this->assertSame([], $this->recorder->writes());
        $this->assertSame(0, $this->recorder->leftOut());
    }

    #[DefineEnvironment('auditDirectQueries')]
    public function testDirectQueriesThatAreAudited(): void
    {
        Article::create(['title' => 'Second']);
        $this->recorder->reset();

        Article::query()->update(['title' => 'Query']);
        DB::table('articles')->where('id', 99)->delete();
        $this->article->title = 'Quiet';
        $this->article->saveQuietly();
        Article::query()->insert([['title' => 'a'], ['title' => 'b'], ['title' => 'c']]);
        $quiet = new Article(['title' => 'Quiet']);
        $quiet->saveQuietly();

        $writes = $this->recorder->writes();
        $this->assertCount(5, $writes, 'The entries are told by their query, not one by one.');
        $this->assertSame(array_fill(0, 5, Outcome::Audited), array_column($writes, 'outcome'));
        $this->assertSame([2, 0, 1, 3, 1], array_column($writes, 'directChanges'));
        $this->assertSame(array_fill(0, 5, null), array_column($writes, 'reason'));
        $this->assertSame(['UPDATE', 'DELETE', 'update', 'INSERT', 'insert'], array_column($writes, 'type'));
    }

    /**
     * Which listener of the query runs first depends on the application.
     */
    #[DefineEnvironment('auditDirectQueries')]
    public function testADirectQueryIsMatchedWhicheverComesFirst(): void
    {
        $connection = DB::connection();
        $event = static fn (string $sql, int $changes): DirectQueryEvent => new DirectQueryEvent($connection, $sql, 'articles', [Article::class], DirectQueryOutcome::Audited, null, $changes);
        $query = static fn (string $sql): QueryExecuted => new QueryExecuted($sql, [], 1.0, $connection);

        $this->recorder->onDirectQuery($event('delete from articles', 3));
        $this->recorder->onQuery($query('delete from articles'));
        $this->recorder->onQuery($query('delete from articles where id = 1'));
        $this->recorder->onDirectQuery($event('delete from articles where id = 1', 4));
        $this->recorder->onQuery($query('delete from articles'));

        $this->assertSame([3, 4, null], array_column($this->recorder->writes(), 'directChanges'));
        $this->assertSame([Outcome::Audited, Outcome::Audited, Outcome::Missing], array_column($this->recorder->writes(), 'outcome'));
    }

    #[DefineEnvironment('auditDirectQueries')]
    public function testADirectQueryIsNotTakenForASaveWithTheSameSql(): void
    {
        $second = Article::create(['title' => 'Second']);
        $this->recorder->reset();

        DB::transaction(function () use ($second): void {
            $this->article->update(['title' => 'Saved']);
            $second->title = 'Quiet';
            $second->saveQuietly();
            $this->article->update(['title' => 'Again']);
        });

        $writes = $this->recorder->writes();
        $this->assertCount(3, $writes);
        $this->assertSame([Outcome::Audited, Outcome::Audited, Outcome::Audited], array_column($writes, 'outcome'));
        $this->assertSame([null, 1, null], array_column($writes, 'directChanges'));
    }

    #[DefineEnvironment('auditDirectQueries')]
    public function testDirectQueriesOfATransaction(): void
    {
        DB::beginTransaction();
        Article::query()->update(['title' => 'Rolled back']);
        DB::rollBack();
        DB::transaction(static fn (): int => Article::query()->update(['title' => 'Kept']));
        DB::beginTransaction();
        Article::query()->update(['title' => 'Open']);

        [$rolledBack, $kept, $open] = $this->recorder->writes();
        $this->assertNotAudited($rolledBack, 'UPDATE', Article::class, 'its transaction was rolled back');
        $this->assertSame(Outcome::Audited, $kept->outcome);
        $this->assertNotAudited($open, 'UPDATE', Article::class, 'its transaction is not committed yet');
        DB::rollBack();
    }

    #[DefineEnvironment('auditDirectQueries')]
    #[DefineEnvironment('logUnauditableQueries')]
    public function testDirectQueriesThatCouldNotBeAudited(): void
    {
        DB::table('articles')->increment('id');

        [$write] = $this->recorder->writes();
        $this->assertMissing($write, 'UPDATE', Article::class, 'direct_queries could not audit it: ');
    }

    #[DefineEnvironment('warnDirectQueries')]
    public function testReportedDirectQueriesStaySuspicious(): void
    {
        Article::query()->update(['title' => 'Query']);

        [$write] = $this->recorder->writes();
        $this->assertMissing($write, 'UPDATE', Article::class, 'a query fires no model event');
    }

    protected function auditDirectQueries(mixed $app): void
    {
        $app['config']->set('auditor.direct_queries', 'audit');
    }

    protected function warnDirectQueries(mixed $app): void
    {
        $app['config']->set('auditor.direct_queries', 'warn');
        $app['config']->set('logging.default', 'null');
    }

    protected function logUnauditableQueries(mixed $app): void
    {
        $app['config']->set('auditor.direct_queries_unsupported', 'log');
        $app['config']->set('logging.default', 'null');
    }

    private function assertMissing(RecordedWrite $write, string $type, string $subject, string $reason): void
    {
        $this->assertWrite(Outcome::Missing, $write, $type, $subject, $reason);
    }

    private function assertNotAudited(RecordedWrite $write, string $type, string $subject, string $reason): void
    {
        $this->assertWrite(Outcome::NotAudited, $write, $type, $subject, $reason);
    }

    private function assertWrite(Outcome $outcome, RecordedWrite $write, string $type, string $subject, string $reason): void
    {
        $this->assertSame([$type, $subject], [$write->type, $write->subject]);
        $this->assertStringStartsWith($reason, (string) $write->reason);
        $this->assertSame($outcome, $write->outcome);
    }
}
