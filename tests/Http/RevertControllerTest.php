<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Http;

use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\RangeFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Revert\ConflictStrategy;
use DH\Auditor\Revert\Obstacle;
use DH\Auditor\Revert\ObstacleKind;
use DH\Auditor\Revert\Reference;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Http\Controllers\RevertController;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\Roots\RootedNote;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use DH\AuditorLaravel\Viewer\ActionReverts;
use Dom\HTMLDocument;
use Dom\Node;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[CoversClass(RevertController::class)]
#[CoversClass(ActionReverts::class)]
#[DefineEnvironment('enableTheReverts')]
final class RevertControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        DB::connection('testing')->getSchemaBuilder()->create('notes', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('post_id')->nullable()->constrained('posts');
            $table->string('body');
            $table->timestamps();
        });
        $this->artisan('audit:schema:update')->assertExitCode(0);
        Gate::define('revertAudit', static fn (User $user): bool => 'alice' === $user->email);
        Post::create(['title' => 'First', 'body' => 'Body']);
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

    public function testAnActionIsRevertedOnceConfirmed(): void
    {
        $hash = $this->editPost('Edited');
        $this->login('alice');

        $url = '/audit/transaction/'.$hash;
        $this->get($url)->assertOk()->assertSee('href="http://localhost'.$url.'/revert"', false);
        $page = $this->get($url.'/revert')->assertOk();
        $cells = \array_map(static fn (Node $cell): string => mb_trim((string) $cell->textContent), \array_slice(iterator_to_array($this->document($page)->querySelectorAll('tbody td')), 0, 5));
        $this->assertSame(['Change', 'Post #1', 'Title', '"Edited"', '"First"'], $cells);
        $this->assertSame('Edited', $this->titleOfThePost(), 'Nothing is written before the confirmation');

        $this->submit($url, $page)->assertStatus(303)->assertRedirect($url);
        $this->assertSame('First', $this->titleOfThePost());
        $this->get($url)->assertOk()->assertSee('The action was reverted.');
        $this->get($url)->assertOk()->assertDontSee('The action was reverted.');

        $entry = $this->latestEntry(Post::class);
        $this->assertSame('alice', $entry->username);
        $this->assertSame(['transactions' => [$hash]], $entry->via['data'] ?? null);
        $this->get('/audit/transaction/'.$entry->transactionId)->assertOk()->assertSee('href="http://localhost'.$url.'"', false);

        $this->get($url.'/revert')->assertOk()->assertSee('There is nothing to revert')->assertDontSee('type="submit"', false);
    }

    public function testTheAbilityIsNeeded(): void
    {
        $url = '/audit/transaction/'.$this->editPost('Edited');
        foreach ([null, 'bob'] as $user) {
            if (null !== $user) {
                $this->login($user);
            }

            $this->get($url)->assertOk()->assertDontSee('/revert"', false);
            $this->get($url.'/revert')->assertForbidden();
            $this->post($url.'/revert')->assertForbidden();
        }
    }

    #[DefineEnvironment('nameAnAbilityThatIsNotDefined')]
    public function testAnAbilityThatIsNotDefinedIsDenied(): void
    {
        $url = '/audit/transaction/'.$this->editPost('Edited');
        $this->login('alice');

        $this->get($url)->assertOk()->assertDontSee('/revert"', false);
        $this->get($url.'/revert')->assertForbidden();
    }

    #[DefineEnvironment('disableTheReverts')]
    public function testTheRevertsAreOffByDefault(): void
    {
        $url = '/audit/transaction/'.$this->editPost('Edited');
        $this->login('alice');

        $this->assertFalse(Route::has('auditor.revert'));
        $this->get($url)->assertOk()->assertDontSee('/revert"', false);
        $this->get($url.'/revert')->assertNotFound();

        // the routes may have been cached before the option was set
        config()->set('auditor.viewer.revert_ability', 'revertAudit');
        $this->get($url)->assertOk()->assertDontSee('/revert"', false);
    }

    public function testAnActionHiddenInPartIsNotReverted(): void
    {
        DB::connection('testing')->transaction(static function (): void {
            Post::findOrFail(1)->update(['title' => 'Edited']);
            RootedNote::create(['body' => 'Note']);
        });
        $this->hide(RootedNote::class, 'viewNotes');
        $url = '/audit/transaction/'.$this->latestEntry(Post::class)->transactionId;
        $this->login('alice');

        $this->get($url)->assertOk()->assertDontSee('/revert"', false);
        $this->get($url.'/revert')->assertForbidden();

        Gate::define('viewNotes', static fn (User $user): bool => true);
        $this->get($url)->assertOk()->assertSee('/revert"', false);
        $this->get($url.'/revert')->assertOk();
    }

    public function testAnActionHiddenInPartByTheReadScopeIsNotReverted(): void
    {
        DB::connection('testing')->transaction(static function (): void {
            Post::findOrFail(1)->update(['title' => 'Edited']);
            Post::create(['title' => 'Second', 'body' => 'Body']);
        });
        $url = '/audit/transaction/'.$this->latestEntry(Post::class)->transactionId;
        $this->app->make(EloquentProvider::class)->getConfiguration()->setReadScope(static function (Query $query): void {
            $query->addFilter(new SimpleFilter(Query::OBJECT_ID, '1'));
        });
        $this->login('alice');

        $this->get($url)->assertOk()->assertDontSee('/revert"', false);
        $this->get($url.'/revert')->assertForbidden();
    }

    public function testAnUnknownActionOrStrategy(): void
    {
        $url = '/audit/transaction/'.$this->editPost('Edited');
        $this->login('alice');

        $this->get('/audit/transaction/01JGMEXAMPLE0000000000000A/revert')->assertNotFound();
        $this->get($url.'/revert?conflict=force')->assertBadRequest();
    }

    public function testTheTokenIsChecked(): void
    {
        $url = '/audit/transaction/'.$this->editPost('Edited');
        $this->login('alice');

        $this->submit($url, $this->get($url.'/revert'), ['_token' => 'forged'])->assertForbidden();
        $this->assertSame('Edited', $this->titleOfThePost());
    }

    #[DefineEnvironment('leaveOutTheWebGroup')]
    public function testNothingIsRevertedWithoutSession(): void
    {
        $url = '/audit/transaction/'.$this->editPost('Edited');
        $this->login('alice');

        $this->submit($url, $this->get($url.'/revert')->assertOk())->assertForbidden();
        $this->assertSame('Edited', $this->titleOfThePost());
    }

    public function testNothingIsWrittenWhenThePlanChanged(): void
    {
        $url = '/audit/transaction/'.$this->editPost('Edited');
        $this->login('alice');
        $page = $this->get($url.'/revert?conflict=overwrite');
        $this->editPost('Edited again');

        $page = $this->submit($url, $page)->assertStatus(409)->assertSee('Nothing was written')->assertSee('&quot;Edited again&quot;', false);
        $this->assertSame('Edited again', $this->titleOfThePost());

        $this->submit($url, $page)->assertRedirect($url);
        $this->assertSame('First', $this->titleOfThePost(), 'The new plan was confirmed');
    }

    public function testAConflictIsShownWithTheWaysToRevertAnyway(): void
    {
        $url = '/audit/transaction/'.$this->editPost('Edited');
        $this->editPost('Edited again');
        $this->login('alice');

        $this->get($url.'/revert')->assertOk()->assertSee('changed since this action.')->assertSee('What prevents the revert')->assertDontSee('type="submit"', false)
            ->assertSee($url.'/revert?conflict=skip', false)->assertSee($url.'/revert?conflict=overwrite', false)
        ;
        $this->get($url.'/revert?conflict=skip')->assertOk()->assertSee('What is not put back')->assertDontSee('What is overwritten')->assertDontSee('type="submit"', false);
        $page = $this->get($url.'/revert?conflict=overwrite')->assertOk()->assertSee('What is overwritten')->assertDontSee('What is not put back');

        $this->submit($url, $page)->assertRedirect($url);
        $this->assertSame('First', $this->titleOfThePost());
    }

    public function testTheObjectsOfAModelTheUserMayNotViewAreNotNamed(): void
    {
        RootedNote::create(['body' => 'Note', 'post_id' => 1]);
        $this->hide(Post::class, 'viewPosts');
        Gate::define('viewPosts', static fn (User $user): bool => false);
        $url = '/audit/transaction/'.$this->latestEntry(RootedNote::class)->transactionId;
        $this->login('alice');

        $reverts = $this->app->make(ActionReverts::class);
        $reader = $this->app->make(Reader::class);
        $obstacle = static fn (string $class): Obstacle => new Obstacle(ObstacleKind::Conflict, new Reference($class, '1'), 'message', 'title');
        $rows = $reverts->obstacles([$obstacle(Post::class), $obstacle(RootedNote::class)], $reader);
        $this->assertSame([null, null], [$rows[0]['object'], $rows[0]['field']]);
        $this->assertSame(['RootedNote #1', 'title'], [(string) $rows[1]['object'], $rows[1]['field']]);

        $refused = static fn (string $class): Obstacle => new Obstacle(ObstacleKind::Referenced, new Reference($class, '1'), $class.'#1: it would be deleted too.');
        $this->assertSame([null, RootedNote::class.'#1: it would be deleted too.'], array_column($reverts->obstacles([$refused(Post::class), $refused(RootedNote::class)], $reader), 'reason'));

        $this->get($url.'/revert')->assertOk()->assertSee('RootedNote #1');
    }

    public function testAnObjectThatTheReadScopeHidesIsNotNamed(): void
    {
        $this->app->make(EloquentProvider::class)->getConfiguration()->setReadScope(static function (Query $query): void {
            $query->addFilter(new SimpleFilter(Query::OBJECT_ID, '1'));
        });
        $obstacle = static fn (string $id): Obstacle => new Obstacle(ObstacleKind::Rejected, new Reference(Post::class, $id), 'Post#'.$id.': refused.', 'title');

        $rows = $this->app->make(ActionReverts::class)->obstacles([$obstacle('1'), $obstacle('2')], $this->app->make(Reader::class));

        $this->assertSame(['Post #1', 'title', 'Post#1: refused.'], [(string) $rows[0]['object'], $rows[0]['field'], $rows[0]['reason']]);
        $this->assertSame([null, null, null], [$rows[1]['object'], $rows[1]['field'], $rows[1]['reason']]);

        // nor is the reason that names no object
        $refused = new Obstacle(ObstacleKind::Rejected, null, 'The database refused the changes.');
        $this->assertSame([['kind' => 'rejected', 'object' => null, 'field' => null, 'reason' => null]], $this->app->make(ActionReverts::class)->obstacles([$refused], $this->app->make(Reader::class)));

        // the kind alone does not tell which object is not audited
        $notAudited = new Obstacle(ObstacleKind::NotAudited, new Reference(Post::class, '1'), 'Note#1, linked to it, is not audited.');
        $this->assertSame(['Note#1, linked to it, is not audited.'], array_column($this->app->make(ActionReverts::class)->obstacles([$notAudited], $this->app->make(Reader::class)), 'reason'));
    }

    /**
     * The values of an object created again come from its whole history.
     */
    public function testTheValuesThatTheReadScopeHidesAreNotShown(): void
    {
        $this->editPost('Hidden');
        $hash = $this->editPost('Edited');
        $last = $this->latestEntry(Post::class)->id;
        $reverts = $this->app->make(ActionReverts::class);
        $reader = $this->app->make(Reader::class);
        $refused = new Obstacle(ObstacleKind::Rejected, new Reference(Post::class, '1'), 'Post#1: "Hidden" is refused.');
        $read = static fn (): array => [
            \array_map(static fn (array $change): array => [$change['old'], $change['new']], $reverts->operations($reverts->plan($hash, ConflictStrategy::Refuse), $reader)[0]['changes']),
            $reverts->obstacles([$refused], $reader)[0]['reason'],
        ];
        $shown = [[['"Edited"', '"Hidden"']], $refused->message];
        $this->assertSame($shown, $read());

        foreach ([[0, $shown], [$last, [[['***', '***']], null]]] as [$from, $expected]) {
            $this->app->make(EloquentProvider::class)->getConfiguration()->setReadScope(static function (Query $query) use ($from): void {
                $query->addFilter(new RangeFilter(Query::ID, $from));
            });
            $this->assertSame($expected, $read());
        }
    }

    public function testARowThatRefersToAnObjectToDelete(): void
    {
        $url = '/audit/transaction/'.$this->latestEntry(Post::class)->transactionId;
        RootedNote::create(['body' => 'Note', 'post_id' => 1]);
        $this->login('alice');

        $this->get($url.'/revert')->assertOk()->assertSee('other rows refer to it')->assertSee('a row of the table &quot;notes&quot; (post_id) refers to it', false);
    }

    public function testTheRevertIsNotFoundWhileAuditorIsDisabled(): void
    {
        $url = '/audit/transaction/'.$this->editPost('Edited');
        $this->login('alice');
        $this->app->make('auditor')->getConfiguration()->disable();

        $this->get($url.'/revert')->assertNotFound();
    }

    public function testTheOptionMustBeAName(): void
    {
        $this->assertNull(AuditorServiceProvider::viewerOptions(true)['revert_ability']);
        $this->assertNull(AuditorServiceProvider::viewerOptions(['revert_ability' => ''])['revert_ability']);
        $this->assertSame('revertAudit', AuditorServiceProvider::viewerOptions(['revert_ability' => 'revertAudit'])['revert_ability']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('The "auditor.viewer.revert_ability" option must be the name of a Gate ability, such as "revertAudit"; bool given.');
        AuditorServiceProvider::viewerOptions(['revert_ability' => true]);
    }

    protected function enableTheReverts(Application $app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('auditor.viewer', ['enabled' => true, 'middleware' => ['web'], 'revert_ability' => 'revertAudit']);
        $app['config']->set('auditor.entities', [Post::class => [], RootedNote::class => []]);
    }

    protected function disableTheReverts(Application $app): void
    {
        $app['config']->set('auditor.viewer.revert_ability', null);
    }

    protected function nameAnAbilityThatIsNotDefined(Application $app): void
    {
        $app['config']->set('auditor.viewer.revert_ability', 'typo');
    }

    protected function leaveOutTheWebGroup(Application $app): void
    {
        $app['config']->set('auditor.viewer.middleware', []);
    }

    private function hide(string $model, string $ability): void
    {
        $configuration = $this->app->make(EloquentProvider::class)->getConfiguration();
        $entities = $configuration->getEntities();
        $entities[$model]['roles'] = ['view' => [$ability]];
        $configuration->setEntities($entities);
    }

    private function editPost(string $title): string
    {
        Post::findOrFail(1)->update(['title' => $title]);

        return (string) $this->latestEntry(Post::class)->transactionId;
    }

    private function latestEntry(string $model): Entry
    {
        return $this->app->make(Reader::class)->createQuery($model)->execute()[0];
    }

    private function titleOfThePost(): string
    {
        return Post::findOrFail(1)->getAttribute('title');
    }

    private function login(string $name): void
    {
        $user = new User(['email' => $name]);
        $user->id = 7;
        $this->actingAs($user);
    }

    /**
     * @param TestResponse<Response> $page
     */
    private function document(TestResponse $page): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR);
    }

    /**
     * @param TestResponse<Response> $page
     * @param array<string, string>  $values
     *
     * @return TestResponse<Response>
     */
    private function submit(string $url, TestResponse $page, array $values = []): TestResponse
    {
        foreach ($this->document($page)->querySelectorAll('form input') as $input) {
            $values += [(string) $input->getAttribute('name') => (string) $input->getAttribute('value')];
        }

        return $this->post($url.'/revert', $values);
    }
}
