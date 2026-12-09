<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Http;

use DH\Auditor\History\HistoryItem;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\AuditorLaravel\History\AuthorNameResolverInterface;
use DH\AuditorLaravel\History\HistoryPhraser;
use DH\AuditorLaravel\Http\Controllers\ViewerController;
use DH\AuditorLaravel\Http\Middleware\AuthorizeViewer;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\Roots\RootedNote;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\Fixtures\Viewer\PostTitleDescriber;
use DH\AuditorLaravel\Tests\TestCase;
use DH\AuditorLaravel\View\ViewerHelpers;
use DH\AuditorLaravel\Viewer\AuditViewerUrlGenerator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * The pages of the audit viewer.
 *
 * @internal
 */
#[CoversClass(ViewerController::class)]
#[CoversClass(AuthorizeViewer::class)]
#[DefineEnvironment('enableTheViewer')]
final class ViewerControllerTest extends TestCase
{
    private const string POST = 'DH-AuditorLaravel-Tests-Fixtures-Post';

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

    public function testOverview(): void
    {
        $post = $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'Why audit?']));
        $post->update(['title' => 'Why audit at all?']);

        $this->viewer('/audit')
            ->assertOk()
            ->assertSee('Overview')
            ->assertSee('data-dh-auditor-entity="'.e(Post::class).'"', false)
            ->assertDontSee('data-dh-auditor-entity="'.e(RootedNote::class).'"', false)
            ->assertSee('alice')
            ->assertSee('href="/audit/'.self::POST.'"', false)
            // the activity graph: one bar per day, linked to the stream of that day
            ->assertSee('dh-auditor-bar-h-', false)
            ->assertSee('date_from='.date('Y-m-d'), false)
        ;
    }

    public function testOverviewSortsTheModels(): void
    {
        Post::create(['title' => 'Post']);
        RootedNote::create(['body' => 'Note']);
        RootedNote::create(['body' => 'Other note']);

        $byName = $this->viewer('/audit?sort=name_desc')->assertOk()->getContent();
        $byCount = $this->viewer('/audit?sort=count_asc')->assertOk()->getContent();
        $invalid = $this->viewer('/audit?sort=unknown')->assertOk()->getContent();

        $this->assertIsString($byName);
        $this->assertIsString($byCount);
        $this->assertIsString($invalid);
        $post = 'data-dh-auditor-entity="'.e(Post::class).'"';
        $note = 'data-dh-auditor-entity="'.e(RootedNote::class).'"';
        $this->assertLessThan(mb_strpos($byName, $post), mb_strpos($byName, $note), 'RootedNote before Post, Z-A.');
        $this->assertLessThan(mb_strpos($byCount, $note), mb_strpos($byCount, $post), 'Post (1 action) before RootedNote (2).');
        $this->assertLessThan(mb_strpos($invalid, $note), mb_strpos($invalid, $post), 'An unknown sort falls back to the name, A-Z.');
    }

    #[DefineEnvironment('disableTheActivityGraph')]
    public function testOverviewWithoutActivityGraph(): void
    {
        Post::create(['title' => 'Post']);

        $this->viewer('/audit')->assertOk()->assertDontSee('dh-auditor-bar-h-', false);
    }

    public function testModelStream(): void
    {
        $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'First']));
        $second = $this->as(8, 'bob', static fn (): Post => Post::create(['title' => 'Second']));
        $second->update(['title' => 'Renamed']);

        $this->viewer('/audit/'.self::POST)
            ->assertOk()
            ->assertSee('3 actions')
            ->assertSeeText('changed Title: Second → Renamed')
            // the filters of the stream
            ->assertSee('<option value="7"', false)
            ->assertSee('<option value="8"', false)
            ->assertSee('<option value="title"', false)
        ;

        $this->viewer('/audit/'.self::POST.'?user=7')->assertOk()->assertSee('1 action')->assertDontSee('Renamed');
        $this->viewer('/audit/'.self::POST.'?type=update')->assertOk()->assertSee('1 action')->assertSeeText('Renamed');
        $this->viewer('/audit/'.self::POST.'?field=title&type=update')->assertOk()->assertSee('1 action');
        $this->viewer('/audit/'.self::POST.'?user=__anonymous__')->assertOk()->assertSee('1 action')->assertSeeText('Renamed');
        $this->viewer('/audit/'.self::POST.'?date_from=2000-01-01&date_to=2000-01-31')->assertOk()->assertSee('no action')->assertSee('Clear period');
    }

    public function testModelStreamRejectsInvalidFilters(): void
    {
        $this->viewer('/audit/'.self::POST.'?date_from=yesterday')->assertBadRequest();
        $this->viewer('/audit/'.self::POST.'?date_from=2026-02-30')->assertBadRequest();
        $this->viewer('/audit/'.self::POST.'?date_from=2026-02-02&date_to=2026-02-01')->assertBadRequest();
        $this->viewer('/audit/App-Models-Unknown')->assertNotFound();
    }

    #[DefineEnvironment('showTwoActionsPerPage')]
    public function testModelStreamPaginatesActions(): void
    {
        foreach (['A', 'B', 'C'] as $title) {
            Post::create(['title' => $title]);
        }

        $this->viewer('/audit/'.self::POST.'?page=2')
            ->assertOk()
            ->assertSee('Page 2 of 2')
            ->assertSeeText('created Post “#1”')
            ->assertDontSeeText('created Post “#3”')
        ;
    }

    public function testObjectHistory(): void
    {
        $post = $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'Why audit?', 'body' => 'Because']));
        $this->as(8, 'bob', static fn (): RootedNote => RootedNote::create(['body' => 'Nice', 'post_id' => $post->id]));
        $post->update(['title' => 'Why audit at all?']);
        Post::create(['title' => 'Another post']);

        $this->viewer('/audit/'.self::POST.'/'.$post->id)
            ->assertOk()
            ->assertSee('<title>Post #'.$post->id.' · auditor</title>', false)
            ->assertSee('created by alice on')
            ->assertSee('3 actions')
            ->assertSeeText('changed Title: Why audit? → Why audit at all?')
            ->assertSee('Who changed what last')
            ->assertSee('posts_audit, notes_audit')
            ->assertSee('createRootQuery(Post, '.$post->id.')')
            ->assertSee('With the attached models')
            ->assertDontSee('Another post')
            // the "who" filter lists the authors of the history
            ->assertSee('<option value="8"', false)
            ->assertSee('href="http://localhost/audit/'.self::POST.'/'.$post->id.'/revisions"', false)
        ;

        $this->viewer('/audit/'.self::POST.'/'.$post->id.'?attached=0')->assertOk()->assertSee('2 actions');
        $this->viewer('/audit/'.self::POST.'/'.$post->id.'?who=8')->assertOk()->assertDontSee('changed Title');
        $this->viewer('/audit/'.self::POST.'/'.$post->id.'?after=not-a-cursor')->assertBadRequest();
    }

    #[DefineEnvironment('showOneActionPerPage')]
    public function testOlderActionsAreLoadedAsAFragment(): void
    {
        $post = Post::create(['title' => 'First']);
        $post->update(['title' => 'Second']);

        $page = $this->viewer('/audit/'.self::POST.'/'.$post->id)->assertOk()->assertSee('data-dh-auditor-more', false);
        preg_match('/<a href="([^"]+)"\s+class="dh-auditor-control[^"]*"\s+data-dh-auditor-more>/', (string) $page->getContent(), $more);
        $this->assertArrayHasKey(1, $more);

        $fragment = $this->viewer(htmlspecialchars_decode($more[1]), [ViewerController::FRAGMENT_HEADER => '1'])->assertOk();
        $this->assertStringNotContainsString('<html', (string) $fragment->getContent());
        $fragment->assertSeeText('created Post “#'.$post->id.'”')->assertDontSee('data-dh-auditor-more', false);
    }

    public function testTransaction(): void
    {
        $post = $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'Why audit?']));
        DB::connection('testing')->transaction(static function () use ($post): void {
            $post->update(['title' => 'Renamed']);
            RootedNote::create(['body' => 'Nice', 'post_id' => $post->id]);
        });
        [$first, $second] = DB::connection('testing')->table('posts_audit')->orderBy('id')->pluck('transaction_id')->all();
        $this->assertIsString($second);

        $this->viewer('/audit/transaction/'.$second)
            ->assertOk()
            ->assertSee('2 objects touched')
            ->assertSee('posts_audit')
            ->assertSee('notes_audit')
            ->assertSee('Renamed')
            ->assertSee('transaction_id')
        ;

        // opened from the history of the post, the action links to the previous one
        $this->viewer('/audit/transaction/'.$second.'?root='.urlencode(Post::class.':'.$post->id))
            ->assertOk()
            ->assertSee('rel="prev"', false)
            ->assertSee(e('/audit/transaction/'.$first), false)
            ->assertDontSee('rel="next"', false)
        ;
        $this->viewer('/audit/transaction/unknown')->assertNotFound();
    }

    public function testUserActions(): void
    {
        $post = $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'Why audit?']));
        $this->as(7, 'alice', static fn (): RootedNote => RootedNote::create(['body' => 'Nice', 'post_id' => $post->id]));
        $this->as(8, 'bob', static fn (): bool => $post->update(['title' => 'Renamed']));

        $this->viewer('/audit/user/7')
            ->assertOk()
            ->assertSee('What alice did')
            ->assertSee('2 actions')
            ->assertSee('blame_id 7')
            ->assertSee(e(User::class))
            ->assertDontSee('Renamed')
        ;
        $this->viewer('/audit/user/7?on='.urlencode(RootedNote::class))->assertOk()->assertSee('1 action');
        $this->viewer('/audit/user/7?on=App-Unknown')->assertBadRequest();
        $this->viewer('/audit/user/99')->assertOk()->assertSee('no action');
    }

    public function testRevisionsAndComparison(): void
    {
        $post = Post::create(['title' => 'First', 'body' => 'Body']);
        $post->update(['title' => 'Second']);
        $post->update(['title' => 'Third']);

        $ids = DB::connection('testing')->table('posts_audit')->orderBy('id')->pluck('id')->all();
        $base = '/audit/'.self::POST.'/'.$post->id;

        $this->viewer($base.'/revisions')->assertOk()->assertSee('Choose the first revision to compare.');
        $this->viewer($base.'/revisions?selected='.$ids[0])
            ->assertOk()
            ->assertSee('aria-current="true"', false)
            ->assertSee(e($base.'/compare?from='.$ids[0].'&to='.$ids[2]), false)
        ;

        $this->viewer($base.'/compare?from='.$ids[2].'&to='.$ids[0])
            ->assertOk()
            ->assertSee('data-field="title"', false)
            ->assertSee('Third')
            ->assertDontSee('data-field="body"', false)
        ;
        $this->viewer($base.'/compare?from='.$ids[0].'&to='.$ids[1])->assertOk()->assertSee('Next');

        $this->viewer($base.'/compare?from='.$ids[0])->assertBadRequest();
        $this->viewer($base.'/compare?from=0&to='.$ids[1])->assertBadRequest();
        $this->viewer($base.'/revisions?selected=abc')->assertBadRequest();
        $this->viewer('/audit/'.self::POST.'/999/compare?from='.$ids[0].'&to='.$ids[1])->assertNotFound();
        $this->viewer('/audit/'.self::POST.'/999/revisions?selected='.$ids[0])->assertNotFound();
    }

    #[DefineEnvironment('restrictThePostsToAuditors')]
    public function testTheRolesOfAModelApply(): void
    {
        $post = Post::create(['title' => 'Secret']);
        RootedNote::create(['body' => 'Public']);
        $user = new User(['email' => 'jane@example.com']);
        $user->id = 42;
        $this->actingAs($user);

        $this->viewer('/audit')->assertOk()->assertDontSee('data-dh-auditor-entity="'.e(Post::class).'"', false);
        $this->viewer('/audit/'.self::POST)->assertForbidden();
        $this->viewer('/audit/'.self::POST.'/'.$post->id)->assertForbidden();
        $this->viewer('/audit/'.self::POST.'/'.$post->id.'/revisions')->assertForbidden();

        Gate::define('auditor', static fn (): bool => true);
        $this->viewer('/audit/'.self::POST)->assertOk();
    }

    public function testTheViewAuditGateGuardsTheWholeViewer(): void
    {
        $this->viewer('/audit')->assertOk();

        Gate::define(AuthorizeViewer::ABILITY, static fn (?User $user): bool => 42 === $user?->id);
        $this->viewer('/audit')->assertForbidden();
        $this->viewer('/audit/'.self::POST)->assertForbidden();

        $user = new User(['email' => 'jane@example.com']);
        $user->id = 42;
        $this->actingAs($user)->viewer('/audit')->assertOk();
    }

    #[DefineEnvironment('describeThePostTitles')]
    public function testTheChangeDescribersOfTheConfigurationApply(): void
    {
        $post = Post::create(['title' => 'Why audit?', 'body' => 'Because']);
        $post->update(['title' => 'Renamed']);
        $post->update(['body' => 'Just because']);

        $this->viewer('/audit/'.self::POST.'/'.$post->id)
            ->assertOk()
            ->assertSeeText('retitled the post')
            ->assertSeeText('touched the post')
            ->assertDontSeeText('changed Title')
        ;
    }

    public function testTheAuthorNameResolverApplies(): void
    {
        $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'Why audit?']));
        // the phraser is built before the application binds its resolver: it reads the binding at each use
        $this->app->make(HistoryPhraser::class);
        $this->app->instance(AuthorNameResolverInterface::class, new class implements AuthorNameResolverInterface {
            public function resolve(int|string $userId, HistoryItem $item): ?string
            {
                return '7' === (string) $userId ? 'Alice Liddell' : null;
            }
        });

        $this->viewer('/audit/'.self::POST)->assertOk()->assertSee('Alice Liddell');
    }

    public function testTheDeletedObjectsAreMarked(): void
    {
        $kept = Post::create(['title' => 'Kept']);
        $deleted = Post::create(['title' => 'Deleted']);
        $deleted->delete();

        $marker = '(deleted)';

        $content = (string) $this->viewer('/audit/'.self::POST)->assertOk()->getContent();
        $this->assertSame(2, mb_substr_count($content, $marker), 'The creation and the deletion of the deleted post.');

        $this->viewer('/audit/'.self::POST.'/'.$kept->id)->assertOk()->assertDontSee($marker);
    }

    #[DefineEnvironment('scopeTheReadsToAlice')]
    public function testTheFilterOptionsOfAStreamStayInTheReadScope(): void
    {
        $post = $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'Why audit?']));
        $this->as(8, 'bob', static fn (): bool => $post->update(['title' => 'Renamed']));
        Post::create(['title' => 'Anonymous']);

        $this->viewer('/audit/'.self::POST)
            ->assertOk()
            ->assertSee('1 action')
            ->assertSee('<option value="7"', false)
            ->assertDontSee('<option value="8"', false)
            ->assertDontSee('bob')
            ->assertSee('<option value="insert"', false)
            ->assertDontSee('<option value="update"', false)
            ->assertDontSee('<option value="__anonymous__"', false)
        ;
    }

    #[DefineEnvironment('skipTheDisabledPosts')]
    public function testAModelWithoutAuditTableHasNoPages(): void
    {
        foreach (['', '/1', '/1/revisions', '/1/compare?from=1&to=2'] as $page) {
            $this->viewer('/audit/'.self::POST.$page)->assertNotFound();
        }

        $this->viewer('/audit')->assertOk()->assertDontSee('data-dh-auditor-entity="'.e(Post::class).'"', false);
    }

    public function testTheEndDateOfTheStreamIncludesItsLastSecond(): void
    {
        Post::create(['title' => 'Late']);
        Post::create(['title' => 'Next day']);
        $ids = DB::connection('testing')->table('posts_audit')->orderBy('id')->pluck('id')->all();
        DB::connection('testing')->table('posts_audit')->where('id', $ids[0])->update(['created_at' => '2026-03-04 23:59:59.400000']);
        DB::connection('testing')->table('posts_audit')->where('id', $ids[1])->update(['created_at' => '2026-03-05 00:00:01.000000']);

        $this->viewer('/audit/'.self::POST.'?date_from=2026-03-04&date_to=2026-03-04')->assertOk()->assertSee('1 action')->assertSeeText('created Post “#1”');
        $this->viewer('/audit/'.self::POST.'?date_to=2026-03-04')->assertOk()->assertSee('1 action');
    }

    public function testTheIdOfAnObjectMayHoldSlashes(): void
    {
        $url = $this->app->make(AuditViewerUrlGenerator::class)->generateEntityUrl(Post::class, 'docs/intro');
        $this->assertSame('/audit/'.self::POST.'/docs/intro', $url);

        $this->viewer($url)->assertOk()->assertSee('<title>Post #docs/intro · auditor</title>', false);
        $this->viewer($url.'/revisions')->assertOk()->assertSee('Choose the first revision to compare.');
        $this->viewer($url.'/compare?from=1&to=2')->assertNotFound();
    }

    public function testTheViewHelpersAreBuiltOncePerRequest(): void
    {
        $helpers = $this->app->make(ViewerHelpers::class);

        $this->assertSame($helpers, $this->app->make(ViewerHelpers::class));
        $this->app->forgetScopedInstances();
        $this->assertNotSame($helpers, $this->app->make(ViewerHelpers::class));
    }

    public function testThePagesAreTranslated(): void
    {
        Post::create(['title' => 'Why audit?']);
        $this->app->setLocale('fr');

        $this->viewer('/audit')->assertOk()->assertSee('<html lang="fr">', false)->assertSee("Vue d'ensemble")->assertSeeText('a créé Post « #1 »');
    }

    public function testTheViewerHasNoInlineScriptNorStyle(): void
    {
        $post = Post::create(['title' => 'Why audit?']);
        $post->update(['title' => 'Renamed']);

        $transaction = DB::connection('testing')->table('posts_audit')->orderBy('id')->value('transaction_id');
        $this->assertIsString($transaction);

        foreach (['/audit', '/audit/'.self::POST, '/audit/'.self::POST.'/'.$post->id, '/audit/transaction/'.$transaction, '/audit/user/x'] as $url) {
            $content = (string) $this->viewer($url)->assertOk()->getContent();
            $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)/i', $content, $url.' has no inline script.');
            $this->assertDoesNotMatchRegularExpression('/\s(on[a-z]+|style)=/i', $content, $url.' has no event handler nor style attribute.');
        }
    }

    public function testEveryClassOfTheViewsCarriesThePrefix(): void
    {
        $unprefixed = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 2).'/resources/views', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $content = (string) file_get_contents((string) $file);
            preg_match_all('/\sclass="([^"]*)"/', $content, $matches);
            foreach ($matches[1] as $classes) {
                // Blade expressions ({{ $tone }}) and the classes of the viewer stylesheet (dh-auditor-…)
                foreach (preg_split('/\s+/', (string) preg_replace('/\{\{.*?\}\}/s', '', $classes)) ?: [] as $class) {
                    if ('' !== $class && !str_starts_with($class, 'dh:') && !str_starts_with($class, 'dh-auditor-')) {
                        $unprefixed[] = basename((string) $file).': '.$class;
                    }
                }
            }
        }

        $this->assertSame([], $unprefixed);
    }

    protected function enableTheViewer(Application $app): void
    {
        // the "web" group encrypts the cookies of the session
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('auditor.viewer', ['enabled' => true, 'middleware' => ['web']]);
        $app['config']->set('auditor.entities', [Post::class => [], RootedNote::class => []]);
    }

    protected function scopeTheReadsToAlice(Application $app): void
    {
        $app['config']->set('auditor.read_scope', static function (Query $query): void {
            $query->addFilter(new SimpleFilter(Query::USER_ID, ['7']));
        });
    }

    protected function skipTheDisabledPosts(Application $app): void
    {
        $app['config']->set('auditor.skip_disabled_entities', true);
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => false], RootedNote::class => []]);
    }

    protected function describeThePostTitles(Application $app): void
    {
        $app['config']->set('auditor.change_describers', [PostTitleDescriber::class]);
    }

    protected function showOneActionPerPage(Application $app): void
    {
        $app['config']->set('auditor.viewer.page_size', 1);
    }

    protected function showTwoActionsPerPage(Application $app): void
    {
        $app['config']->set('auditor.viewer.page_size', 2);
    }

    protected function disableTheActivityGraph(Application $app): void
    {
        $app['config']->set('auditor.viewer.activity_graph', false);
    }

    protected function restrictThePostsToAuditors(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['roles' => ['view' => ['auditor']]], RootedNote::class => []]);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return TestResponse<Response>
     */
    private function viewer(string $uri, array $headers = []): TestResponse
    {
        return $this->get($uri, $headers);
    }

    /**
     * Runs $change as the user $id, named $name.
     *
     * @template T
     *
     * @param \Closure(): T $change
     *
     * @return T
     */
    private function as(int $id, string $name, \Closure $change): mixed
    {
        $user = new User(['email' => $name]);
        $user->id = $id;
        $this->actingAs($user);

        try {
            return $change();
        } finally {
            $this->app->make('auth')->forgetGuards();
        }
    }
}
