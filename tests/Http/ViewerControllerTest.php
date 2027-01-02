<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Http;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use DH\Auditor\History\HistoryItem;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use DH\AuditorLaravel\AuditorServiceProvider;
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
use DH\AuditorLaravel\Viewer\ActivityGraphProvider;
use DH\AuditorLaravel\Viewer\AuditViewerUrlGenerator;
use DH\AuditorLaravel\Viewer\ObjectHistory;
use DH\AuditorLaravel\Viewer\Overview;
use DH\AuditorLaravel\Viewer\WholeActions;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\Application;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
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
#[CoversClass(ObjectHistory::class)]
#[CoversClass(Overview::class)]
#[CoversClass(WholeActions::class)]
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

        // the counts and the filter lists are cached all the same
        $this->as(9, 'carol', static fn (): Post => Post::create(['title' => 'Second']));
        $cache = $this->app->make(ActivityGraphProvider::class);
        $this->assertSame(1, $cache->getActionCount(Post::class, static fn (): int => -1), 'The overview keeps its counts.');
        $this->viewer('/audit/'.self::POST)->assertOk()->assertSee('1 action');
        $this->assertNotSame([], $cache->getFilterOptions(Post::class, static fn (): array => []));
    }

    public function testTheCachedValuesOfADatabaseAreNotReadInAnother(): void
    {
        $post = $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'Post']));
        $this->viewer('/audit/'.self::POST)->assertOk()->assertSee('1 action')->assertSee('alice');
        $this->viewer('/audit/'.self::POST.'/'.$post->id)->assertOk()->assertSee('alice');
        $graph = fn (): int => array_sum($this->app->make(ActivityGraphProvider::class)->getActivityDataWithRaw(Post::class, $this->app->make(Reader::class))['raw']);
        $this->assertSame(1, $graph());

        // the database of another tenant, behind the same connection: the same post, changed by other users
        $copy = sys_get_temp_dir().'/dh_auditor_'.bin2hex(random_bytes(8)).'.db';
        $connection = $this->app->make('db')->connection('testing');
        $connection->statement('VACUUM INTO ?', [$copy]);
        $original = $connection->getPdo();

        try {
            $connection->setPdo(new \PDO('sqlite:'.$copy));
            $connection->update("UPDATE posts_audit SET blame = REPLACE(blame, 'alice', 'bob')");
            $this->as(8, 'carol', static fn (): bool => $post->update(['title' => 'Changed']));

            $this->viewer('/audit/'.self::POST)->assertOk()->assertSee('2 actions')->assertSee('bob')->assertDontSee('alice');
            $this->viewer('/audit/'.self::POST.'/'.$post->id)->assertOk()->assertSee('bob')->assertDontSee('alice');
            $this->assertSame(2, $graph());
        } finally {
            $connection->setPdo($original);
            unlink($copy);
        }
    }

    public function testTheCachedValuesOfAServerAreNotReadOnAnother(): void
    {
        $cache = $this->app->make(ActivityGraphProvider::class);
        config()->set('database.connections.testing.host', 'one');
        $this->assertSame(1, $cache->getActionCount(Post::class, static fn (): int => 1));

        config()->set('database.connections.testing.host', 'two');
        $this->assertSame(2, $cache->getActionCount(Post::class, static fn (): int => 2));
    }

    public function testTheDatabaseOfTheAttachedModelsCounts(): void
    {
        $post = $this->as(7, 'alice', static function (): Post {
            $post = Post::create(['title' => 'Post']);
            RootedNote::create(['body' => 'Nice', 'post_id' => $post->id]);

            return $post;
        });

        // the notes are audited in another database
        $copy = sys_get_temp_dir().'/dh_auditor_'.bin2hex(random_bytes(8)).'.db';
        DB::connection('testing')->statement('VACUUM INTO ?', [$copy]);
        $notes = new SQLiteConnection(new \PDO('sqlite:'.$copy), $copy, '', ['driver' => 'sqlite']);
        $provider = $this->app->make(EloquentProvider::class);
        $provider->registerStorageService(new StorageService('notes', $notes));
        $services = $provider->getStorageServices();
        $provider->getConfiguration()->setStorageMapper(static fn (string $entity): StorageService => RootedNote::class === $entity ? $services['notes'] : array_values($services)[0]);
        $history = $this->app->make(ObjectHistory::class);
        $names = static fn (bool $attached): array => array_column($history->authors(Post::class, (string) $post->id, $attached)['users'], 'name');

        try {
            $this->assertSame(['alice'], $names(true));

            // it alone is switched
            $notes->update("UPDATE notes_audit SET blame = REPLACE(blame, 'alice', 'bob'), blame_id = '8'");
            $notes->statement('VACUUM INTO ?', [$copy.'2']);
            $notes->setPdo(new \PDO('sqlite:'.$copy.'2'));

            $this->assertSame(['alice', 'bob'], $names(true));
            $this->assertSame(['alice'], $names(false));
        } finally {
            \array_map(unlink(...), array_filter([$copy, $copy.'2'], is_file(...)));
        }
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
    #[DefineEnvironment('showTwoActionsPerPage')]
    public function testModelStreamReadsOlderActionsByCursor(): void
    {
        foreach (['A', 'B', 'C', 'D', 'E'] as $title) {
            Post::create(['title' => $title]);
        }

        // an entry without transaction id is an action of its own
        DB::connection('testing')->table('posts_audit')->where('object_id', '1')->update(['transaction_id' => null]);

        $first = $this->viewer('/audit/'.self::POST)->assertOk()->assertSee('5 actions')->assertDontSee('page=', false);
        $keys = $this->actionKeys($first);
        $this->assertCount(2, $keys, 'A page holds page_size actions.');
        $more = $this->moreLink($first);
        $this->assertNotNull($more);
        $this->assertStringStartsWith('http://localhost/audit/'.self::POST.'?after=', $more);

        $fragments = 0;
        while (null !== $more) {
            $this->assertLessThan(5, ++$fragments, 'The cursor moves forward.');
            $fragment = $this->viewer($more, [ViewerController::FRAGMENT_HEADER => '1'])->assertOk();
            $this->assertStringNotContainsString('<html', (string) $fragment->getContent());
            $this->assertLessThanOrEqual(2, \count($this->actionKeys($fragment)));
            array_push($keys, ...$this->actionKeys($fragment));
            $more = $this->moreLink($fragment);
        }

        $this->assertCount(5, $keys, 'Every action is read once, the one without transaction id too.');
        $this->assertSame($keys, array_values(array_unique($keys)));
        $this->assertStringContainsString('created Post “#1”', strip_tags((string) $fragment->getContent()), 'The oldest action comes last.');

        $more = $this->moreLink($first);
        $this->assertNotNull($more);
        $page = $this->viewer($more)->assertOk()->assertSee('5 actions');
        $this->assertStringContainsString('<html', (string) $page->getContent(), 'Without the header, the link opens a whole page.');
        $this->assertSame(\array_slice($this->actionKeys($page), 0, 1), \array_slice($this->actionKeys($this->viewer($more, [ViewerController::FRAGMENT_HEADER => '1'])), 0, 1));

        $this->viewer('/audit/'.self::POST.'?after=not-a-cursor')->assertBadRequest();
    }

    #[DefineEnvironment('showOneActionPerPage')]
    public function testModelStreamCursorKeepsTheFilters(): void
    {
        $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'Third']));
        $this->as(8, 'bob', static fn (): Post => Post::create(['title' => 'Other']));
        $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'Second']));
        $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'First']));

        $first = $this->viewer('/audit/'.self::POST.'?user=7&type=insert')->assertOk()->assertSee('3 actions')->assertSeeText('created Post “#4”');
        $more = $this->moreLink($first);
        $this->assertNotNull($more);
        parse_str((string) parse_url($more, PHP_URL_QUERY), $query);
        $keys = array_keys($query);
        sort($keys);
        $this->assertSame(['after', 'day', 'type', 'user'], $keys);

        $this->viewer($more, [ViewerController::FRAGMENT_HEADER => '1'])->assertOk()->assertSeeText('created Post “#3”')->assertDontSeeText('created Post “#2”');
    }

    public function testModelStreamCachesItsCountAndFilterOptions(): void
    {
        $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'First']));
        $this->viewer('/audit/'.self::POST.'?user=7')->assertOk()->assertSee('1 action');
        $this->viewer('/audit/'.self::POST)->assertOk()->assertSee('1 action');

        $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'Second']));
        $this->as(9, 'carol', static fn (): Post => Post::create(['title' => 'Third']));

        $this->viewer('/audit/'.self::POST.'?user=7')
            ->assertOk()
            ->assertSee('1 action')                 // the count of a filtered stream is cached
            ->assertSeeText('created Post “#2”')    // the actions are read again
        ;
        $this->viewer('/audit/'.self::POST)
            ->assertOk()
            ->assertSee('1 action')                 // so is the count of the whole stream
            ->assertDontSee('<option value="9"', false) // and the filter options
        ;

        $cache = $this->app->make(ActivityGraphProvider::class);
        $today = now()->format('Y-m-d');
        $this->viewer('/audit/'.self::POST.'?user=7&date_from='.$today)->assertOk()->assertSee('2 actions');
        $this->assertSame(-1, $cache->getFilteredActionCount(Post::class, ['user' => '7', 'date_from' => $today], static fn (): int => -1), 'Nor are periods.');
        $this->viewer('/audit/'.self::POST.'?user=7&date_to='.$today)->assertOk()->assertSee('2 actions');
        $this->assertSame(-1, $cache->getFilteredActionCount(Post::class, ['user' => '7', 'date_to' => $today], static fn (): int => -1));
        $this->viewer('/audit/'.self::POST.'?user=9')->assertOk()->assertSee('1 action');
        $this->as(9, 'carol', static fn (): Post => Post::create(['title' => 'Fourth']));
        $this->viewer('/audit/'.self::POST.'?user=9')->assertOk()->assertSee('2 actions'); // free values are not cached

        $cached = static fn (array $filters): int => $cache->getFilteredActionCount(Post::class, $filters, static fn (): int => -1);
        $this->assertSame(1, $cached(['user' => '7']), 'Kept under the filters of the request.');
        $this->assertSame(-1, $cached(['user' => '9']));
        $this->viewer('/audit/'.self::POST.'?type=bogus')->assertOk();
        $this->viewer('/audit/'.self::POST.'?type=insert&user=7')->assertOk();
        $this->assertSame(-1, $cached(['type' => 'bogus']), 'Nor are free types.');
        $this->assertSame(2, $cached(['type' => 'insert', 'user' => '7']), 'Known values are.');
        $this->viewer('/audit/'.self::POST.'?field=no_such_field')->assertOk();
        $this->viewer('/audit/'.self::POST.'?field=title')->assertOk();
        $this->assertSame(-1, $cached(['field' => 'no_such_field']), 'Nor are free fields.');
        $this->assertSame(4, $cached(['field' => 'title']), 'An attribute is known.');

        $this->artisan('audit:cache:clear', ['--entity' => Post::class])->assertExitCode(0);
        $this->viewer('/audit/'.self::POST)->assertOk()->assertSee('4 actions')->assertSee('<option value="9"', false);
        $this->viewer('/audit/'.self::POST.'?user=7')->assertOk()->assertSee('2 actions');
    }

    public function testModelStreamSharesTheCountsOfTheOverview(): void
    {
        Post::create(['title' => 'First']);
        $this->viewer('/audit')->assertOk();
        Post::create(['title' => 'Second']);

        $this->viewer('/audit/'.self::POST)->assertOk()->assertSee('1 action')->assertSeeText('created Post “#2”');
    }

    public function testModelStreamCachesTheCountOfTheAnonymousEntries(): void
    {
        Post::create(['title' => 'First']);
        $this->viewer('/audit/'.self::POST.'?user=__anonymous__')->assertOk()->assertSee('1 action');
        Post::create(['title' => 'Second']);

        $this->viewer('/audit/'.self::POST.'?user=__anonymous__')->assertOk()->assertSee('1 action');
    }

    #[DefineEnvironment('scopeTheReadsToAlice')]
    public function testModelStreamIsNotCachedUnderAReadScope(): void
    {
        $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'First']));
        $this->viewer('/audit/'.self::POST.'?user=7')->assertOk()->assertSee('1 action');
        $this->viewer('/audit/'.self::POST)->assertOk()->assertSee('1 action');
        $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'Second']));

        $this->viewer('/audit/'.self::POST.'?user=7')->assertOk()->assertSee('2 actions');
        $this->viewer('/audit/'.self::POST)->assertOk()->assertSee('2 actions');
    }

    #[DefineEnvironment('showOneActionPerPage')]
    public function testModelStreamWithoutOlderActions(): void
    {
        Post::create(['title' => 'Alone']);

        $this->viewer('/audit/'.self::POST)->assertOk()->assertSee('1 action')->assertDontSee('data-dh-auditor-more', false);
    }

    public function testTheDetailsOfAnActionLoadWhenOpened(): void
    {
        [$first, $second] = DB::connection('testing')->transaction(static fn (): array => [Post::create(['title' => 'Title A', 'body' => 'Body A']), Post::create(['title' => 'Title B', 'body' => 'Body B'])]);
        // one action on both posts
        DB::connection('testing')->transaction(static function () use ($first, $second): void {
            $first->update(['title' => 'Title A2']);
            $second->update(['body' => 'Body B2']);
        });

        $lists = [
            'object history, attached models left out' => ['/audit/'.self::POST.'/'.$first->id.'?attached=0', ['Post #'.$first->id]],
            'model stream' => ['/audit/'.self::POST, ['Post #'.$second->id, 'Post #'.$first->id]],
            'model stream, one field' => ['/audit/'.self::POST.'?field=body', ['Post #'.$second->id]],
        ];
        foreach ($lists as $name => [$url, $objects]) {
            $content = (string) $this->viewer($url)->assertOk()->getContent();
            $action = $this->firstAction($content);
            $this->assertStringNotContainsString('<table', $action, $name.': the list renders no details.');
            $this->assertSame(1, preg_match('/data-dh-auditor-details-src="([^"]+)">\s*<a href="([^"]+)"/', $action, $placeholder), $name);
            $this->assertSame(1, preg_match('/<a href="([^"]+)"\s+aria-label=/', $action, $time), $name);
            $this->assertStringStartsWith(htmlspecialchars_decode($time[1]), htmlspecialchars_decode($placeholder[2]), $name.': without JavaScript, the link opens the action.');

            $details = (string) $this->viewer(htmlspecialchars_decode($placeholder[1]), [ViewerController::FRAGMENT_HEADER => '1'])->assertOk()->getContent();
            $this->assertStringNotContainsString('<html', $details, $name.': only the details.');
            $this->assertStringContainsString('<table', $details, $name);
            preg_match_all('/<span class="[^"]*" title="[^"]*">(Post #\d+)<\/span>/', $details, $cells);
            $found = array_values(array_unique($cells[1]));
            sort($found);
            sort($objects);
            $this->assertSame($objects, $found, $name.': the entries of the action the list keeps.');
        }

        $this->viewer('/audit/'.self::POST.'?details=01JNOTANACTIONOFTHISTABLE0', [ViewerController::FRAGMENT_HEADER => '1'])->assertNotFound();
        $this->viewer('/audit/'.self::POST.'?details=01JNOTANACTIONOFTHISTABLE0')->assertOk()->assertSee('<html', false);
    }

    public function testTheDetailsOfAnActionOfAUserLoadWhenOpened(): void
    {
        $this->as(7, 'alice', static fn (): mixed => DB::connection('testing')->transaction(static function (): void {
            $post = Post::create(['title' => 'Why audit?']);
            RootedNote::create(['body' => 'Nice', 'post_id' => $post->id]);
        }));

        $content = (string) $this->viewer('/audit/user/7?what=insert')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/data-dh-auditor-details-src="([^"]+)"/', $this->firstAction($content), $src));
        $src = htmlspecialchars_decode($src[1]);
        parse_str((string) parse_url($src, PHP_URL_QUERY), $query);
        $this->assertSame(['what', 'details'], array_keys($query), 'The filters of the list are kept.');

        $details = (string) $this->viewer($src, [ViewerController::FRAGMENT_HEADER => '1'])->assertOk()->getContent();
        $this->assertStringContainsString('Post #1', $details, 'The entries of the action across the audit tables.');
        $this->assertStringContainsString('RootedNote #1', $details);

        $details = (string) $this->viewer('/audit/user/7?on='.urlencode(Post::class).'&details='.$query['details'], [ViewerController::FRAGMENT_HEADER => '1'])->assertOk()->getContent();
        $this->assertStringContainsString('Post #1', $details);
        $this->assertStringNotContainsString('RootedNote #1', $details, 'Only the model of the list.');

        $this->assertStringContainsString('<html', (string) $this->viewer($src)->assertOk()->getContent(), 'Without the header, the page of the user.');
    }

    public function testTheDetailsOfALegacyActionOfAnUpgradedTableLoadWhenOpened(): void
    {
        $post = Post::create(['title' => 'Old']);
        $post->update(['title' => 'Older']);
        Post::create(['title' => 'Another']);
        // entries written before schema v2: their transaction is the transaction_hash kept by the upgrade
        DB::connection('testing')->getSchemaBuilder()->table('posts_audit', static function (Blueprint $table): void {
            $table->string('transaction_hash', 40)->nullable();
        });
        DB::connection('testing')->table('posts_audit')->update(['transaction_hash' => DB::raw("'hash' || id"), 'transaction_id' => null]);

        foreach (['/audit/'.self::POST.'/'.$post->id, '/audit/'.self::POST] as $url) {
            $action = $this->firstAction((string) $this->viewer($url)->assertOk()->getContent());
            $this->assertSame(1, preg_match('/data-dh-auditor-details-src="([^"]+)"/', $action, $src), $url);
            $src = htmlspecialchars_decode($src[1]);
            $this->assertStringContainsString('details=hash', $src, $url);

            $this->assertStringContainsString('<table', (string) $this->viewer($src, [ViewerController::FRAGMENT_HEADER => '1'])->assertOk()->getContent(), $url);
        }
    }

    public function testTheDetailsOfAnEntryWithoutTransactionAreRendered(): void
    {
        Post::create(['title' => 'Alone']);
        DB::connection('testing')->table('posts_audit')->update(['transaction_id' => null]);

        $action = $this->firstAction((string) $this->viewer('/audit/'.self::POST)->assertOk()->getContent());
        $this->assertStringNotContainsString('data-dh-auditor-details-src', $action, 'No action to load the details from.');
        $this->assertStringContainsString('<table', $action, 'The details are in the list.');
    }

    public function testTheChangesOfAnAgent(): void
    {
        $post = $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'Draft']));
        $context = BlameContext::agent('support', 'RenamePost', 'call_1', 'run_1');
        $this->as(7, 'alice', fn () => $this->app->make(BlameContextStack::class)->run($context, static fn (): bool => $post->update(['title' => 'Published'])));

        $this->viewer('/audit/'.self::POST.'/'.$post->id.'?origin=agent')
            ->assertOk()
            ->assertSee('<option value="agent" selected', false)
            ->assertSee('Agent “support” (for alice)')
            ->assertSee('via agent · support · RenamePost')
            ->assertSeeText('changed Title: Draft → Published')
            ->assertDontSee('created Post')
        ;
        $this->viewer('/audit/user/7')->assertOk()->assertSee('<title>alice · auditor</title>', false);
        $this->viewer('/audit/'.self::POST.'/'.$post->id.'/revisions')->assertOk()->assertSee('via agent · support · RenamePost');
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

    #[DefineEnvironment('auditDirectQueries')]
    public function testTheActionsOfADirectQueryCarryABadge(): void
    {
        $post = Post::create(['title' => 'First', 'body' => 'Body']);
        Post::query()->whereKey($post->id)->update(['title' => 'Second']);
        $post->refresh()->update(['title' => 'Third']);

        $base = '/audit/'.self::POST.'/'.$post->id;
        $content = (string) $this->viewer($base)->assertOk()->getContent();
        $this->assertSame(1, mb_substr_count($content, 'data-dh-auditor-direct>SQL</span>'), 'Only the action of the query has the badge.');
        $this->assertStringContainsString('fires no model event', $content);

        $ids = DB::connection('testing')->table('posts_audit')->orderBy('id')->pluck('id')->all();
        $this->assertCount(3, $ids);
        $this->viewer($base.'/revisions')->assertOk()->assertSeeText('(SQL query run without model events)');
        $content = (string) $this->viewer($base.'/compare?from='.$ids[1].'&to='.$ids[2])->assertOk()->getContent();
        $this->assertSame(1, mb_substr_count($content, 'data-dh-auditor-direct>SQL</span>'), 'Only the compared revision of the query has it.');

        $transaction = DB::connection('testing')->table('posts_audit')->where('id', $ids[1])->value('transaction_id');
        $this->assertStringContainsString('data-dh-auditor-direct', (string) $this->viewer('/audit/transaction/'.$transaction)->assertOk()->getContent());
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

    #[DefineEnvironment('useALayoutOfTheApplication')]
    public function testEveryPageExtendsTheConfiguredLayout(): void
    {
        $this->app->make('view')->addNamespace('fixtures', __DIR__.'/../Fixtures/views');
        $post = $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'First']));
        $post->update(['title' => 'Second']);
        $rows = DB::connection('testing')->table('posts_audit')->orderBy('id')->get(['id', 'transaction_id']);
        $base = '/audit/'.self::POST;

        foreach ([
            '/audit',
            $base,
            $base.'/'.$post->id,
            $base.'/'.$post->id.'/revisions',
            $base.'/'.$post->id.'/compare?from='.$rows[0]->id.'&to='.$rows[1]->id,
            '/audit/transaction/'.$rows[0]->transaction_id,
            '/audit/user/7',
        ] as $uri) {
            $this->viewer($uri)
                ->assertOk()
                ->assertSee('data-host-layout', false)
                ->assertSee('data-dh-auditor-viewer', false)
                ->assertDontSee('data-dh-auditor-theme-toggle', false)
            ;
        }
    }

    /**
     * auditor-filament sets the options of the viewer once the panels are known.
     */
    public function testTheRoutesMayBeLoadedLater(): void
    {
        $url = $this->app->make(AuditViewerUrlGenerator::class)->generateUserUrl(7);
        $this->assertSame('/audit/user/7', $url);

        Route::setRoutes(new RouteCollection());
        $provider = new AuditorServiceProvider($this->app);
        $provider->deferRoutes();
        $provider->boot();
        $this->assertSame([], Route::getRoutes()->getRoutes());
        $this->assertNull($this->app->make(AuditViewerUrlGenerator::class)->generateUserUrl(7), 'No link to a route that does not exist (cached before the viewer was turned on).');

        config()->set('auditor.viewer.prefix', 'admin/audit');
        $provider->loadRoutes();
        Route::getRoutes()->refreshNameLookups();
        $this->assertSame('/admin/audit/user/7', $this->app->make(AuditViewerUrlGenerator::class)->generateUserUrl(7));
    }

    #[DefineEnvironment('limitTheViewerToADomain')]
    public function testTheViewerOnADomain(): void
    {
        $post = Post::create(['title' => 'First']);
        $path = '/audit/'.self::POST.'/'.$post->id;

        $this->viewer('http://localhost/audit')->assertNotFound();
        $this->viewer('http://localhost/audit/export')->assertNotFound();
        $this->viewer('http://admin.example.com/audit')->assertOk();
        $this->viewer('http://admin.example.com'.$path)->assertOk();

        $urls = $this->app->make(AuditViewerUrlGenerator::class);
        $this->assertSame('http://admin.example.com'.$path, $urls->generateEntityUrl($post), 'Linked from the other domains.');
        $this->assertSame('http://admin.example.com/audit/transaction/x', $urls->generateTransactionUrl('x'));
        $this->assertSame('http://admin.example.com/audit/user/7', $urls->generateUserUrl(7));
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
        $this->assertSame(1, mb_substr_count($content, $marker), 'The creation of the deleted post: the phrase of the deletion already says it.');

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

    protected function limitTheViewerToADomain(Application $app): void
    {
        $app['config']->set('auditor.viewer.domain', 'admin.example.com');
    }

    protected function enableTheViewer(Application $app): void
    {
        // the "web" group encrypts the cookies of the session
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('auditor.viewer', ['enabled' => true, 'middleware' => ['web']]);
        $app['config']->set('auditor.entities', [Post::class => [], RootedNote::class => []]);
    }

    protected function useALayoutOfTheApplication(Application $app): void
    {
        $app['config']->set('auditor.viewer', ['enabled' => true, 'middleware' => ['web'], 'layout' => 'fixtures::layout']);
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
     * The keys of the actions of a page or fragment, in their order.
     *
     * @return list<string>
     */
    protected function auditDirectQueries(mixed $app): void
    {
        $app['config']->set('auditor.direct_queries', 'audit');
    }

    private function actionKeys(TestResponse $response): array
    {
        preg_match_all('/data-dh-auditor-action="([^"]+)"/', (string) $response->getContent(), $matches);

        return $matches[1];
    }

    /**
     * The "show older actions" link of a page or fragment, or null.
     *
     * @param TestResponse<Response> $response
     */
    private function moreLink(TestResponse $response): ?string
    {
        return 1 === preg_match('/<a href="([^"]+)"\s+class="dh-auditor-control[^"]*"\s+data-dh-auditor-more>/', (string) $response->getContent(), $more) ? htmlspecialchars_decode($more[1]) : null;
    }

    /**
     * The HTML of the first action of a list.
     */
    private function firstAction(string $content): string
    {
        $this->assertSame(1, preg_match('/<li [^>]*data-dh-auditor-action="[^"]+".*?<\/li>/s', $content, $action));

        return $action[0];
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
