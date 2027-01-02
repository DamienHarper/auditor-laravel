<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\View\Components;

use DH\Auditor\Auditor;
use DH\Auditor\History\ChangeExtractor;
use DH\Auditor\History\HistoryGrouper;
use DH\Auditor\History\HistoryItem;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\Roots\RootedNote;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\Fixtures\Viewer\HtmlNote;
use DH\AuditorLaravel\Tests\Fixtures\Viewer\Note;
use DH\AuditorLaravel\Tests\TestCase;
use DH\AuditorLaravel\View\Components\History;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\ViewException;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * <x-auditor::history>: the history of a model in the pages of the application.
 *
 * @internal
 */
#[CoversClass(History::class)]
#[DefineEnvironment('auditPostsAndNotes')]
final class HistoryTest extends TestCase
{
    private Post $post;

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
        $this->app->make('view')->addNamespace('fixtures', \dirname(__DIR__, 2).'/Fixtures/views');

        // five actions: the post, a note on it, the post, the note, the post
        $this->post = Post::create(['title' => 'Why audit?']);
        $note = RootedNote::create(['body' => 'Nice', 'post_id' => $this->post->id]);
        $this->post->update(['title' => 'Why audit at all?']);
        $note->update(['body' => 'Edited alone']);
        $this->post->update(['body' => 'Because.']);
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

    public function testActionsOfTheModel(): void
    {
        $document = $this->render(['model' => $this->post]);

        $section = $this->one($document, 'section[data-dh-auditor-history]');
        $this->assertSame(Post::class.':'.$this->post->id, $section->getAttribute('data-dh-auditor-history'));
        $this->assertNotEmpty($section->getAttribute('data-dh-auditor-first-cursor'), 'The position of the most recent entry is exposed.');
        $this->assertCount(5, $document->querySelectorAll('[data-dh-auditor-action]'));
        $this->assertCount(0, $document->querySelectorAll('[data-dh-auditor-details]'), 'No technical details by default.');
        $this->assertCount(0, $document->querySelectorAll('[data-dh-auditor-older]'), 'One page holds the whole history.');
        $this->assertNotCount(0, $document->querySelectorAll('a[href*="root="]'), 'The actions open with the history they come from.');
        $this->assertSame('Activity', mb_trim((string) $this->one($document, 'h2')->textContent));
        $links = $document->querySelectorAll('section > div > a');
        $this->assertCount(1, $links);
        $viewer = $links->item(0);
        $this->assertInstanceOf(Element::class, $viewer);
        $this->assertStringEndsWith('/audit/DH-AuditorLaravel-Tests-Fixtures-Post/'.$this->post->id, (string) $viewer->getAttribute('href'));
        $this->assertStringContainsString('Open in the viewer', (string) $viewer->textContent);
    }

    /**
     * The classes of the component carry the dh: prefix of the precompiled app.css; the class given by the page is
     * kept as is.
     */
    public function testClassesCarryThePrefix(): void
    {
        $document = $this->render(['model' => $this->post, 'limit' => 1, 'details' => true, 'class' => 'my-history']);

        $classes = [];
        foreach ($document->querySelectorAll('[class]') as $node) {
            array_push($classes, ...(preg_split('/\s+/', (string) $node->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: []));
        }

        $this->assertContains('my-history', $classes, 'The class of the page.');
        $this->assertSame(['my-history'], array_values(array_unique(array_filter($classes, static fn (string $class): bool => !str_starts_with($class, 'dh:') && !str_starts_with($class, 'dh-auditor-')))));
        $this->assertNotCount(0, $document->querySelectorAll('[data-dh-auditor-details]'), 'The details are rendered too.');
        $this->assertNotCount(0, $document->querySelectorAll('[data-dh-auditor-older]'), 'And the link to older actions.');
    }

    public function testElementsAreMixedBySortKey(): void
    {
        $items = $this->items();

        $document = $this->render([
            'model' => $this->post,
            'with' => [
                new Note('oldest', '0000'),
                new Note('between', $items[1]->entries[0]->getSortKey().'~'),
                new Note('tie', $items[1]->entries[0]->getSortKey()),
                new Note('newest', '9999'),
            ],
        ]);

        $lines = [];
        foreach ($document->querySelectorAll('ol > li') as $li) {
            $lines[] = $li->hasAttribute('data-dh-auditor-element') ? mb_trim((string) $li->textContent) : 'action';
        }

        // right before the action it is newer than, right after the action of the same sort key
        $this->assertSame(['note:newest', 'action', 'note:between', 'action', 'note:tie', 'action', 'action', 'action', 'note:oldest'], $lines);
    }

    public function testEveryElementIsShownOnceAcrossThePages(): void
    {
        $items = $this->items();

        $notes = [new Note('newest', '9999'), new Note('oldest', '0000')];
        foreach ($items as $i => $item) {
            // one note right before each action, one right after
            $notes[] = new Note('before-'.$i, $item->entries[0]->getSortKey().'~');
            $notes[] = new Note('after-'.$i, mb_substr($item->entries[\count($item->entries) - 1]->getSortKey(), 0, -1));
            // the same sort key as the action: shown right after it
            $notes[] = new Note('tie-'.$i, $item->entries[0]->getSortKey());
        }

        [$actions, $shown, $urls] = $this->walk(['model' => $this->post, 'with' => $notes, 'limit' => 1], '/posts/1?tab=activity');
        $this->assertCount(4, $urls);
        foreach ($urls as $url) {
            $this->assertStringContainsString('tab=activity', $url, 'The query string of the page is kept.');
        }

        $this->assertSame(\count($items), $actions);
        $expected = \array_map(\strval(...), $notes);
        $this->assertCount(\count($expected), $shown, 'No element is lost nor shown twice.');
        $this->assertEqualsCanonicalizing($expected, $shown);
        $this->assertSame('note:newest', $shown[0]);
        $this->assertSame('note:oldest', $shown[\count($shown) - 1]);
    }

    public function testPagesHoldActions(): void
    {
        // actions of one entry, and actions of several entries (a post and its notes) in between
        $post = Post::create(['title' => 'Why audit?']);
        foreach (['A', 'B', 'C'] as $round) {
            $post->update(['title' => 'Title '.$round]);
            DB::connection('testing')->transaction(static function () use ($post, $round): void {
                foreach ([1, 2, 3] as $i) {
                    RootedNote::create(['body' => $round.$i, 'post_id' => $post->id]);
                }

                $post->update(['body' => 'Body '.$round]);
            });
        }

        $items = HistoryGrouper::byTransaction($this->entries($post));
        $this->assertCount(7, $items);
        $this->assertTrue(array_any($items, static fn (HistoryItem $item): bool => \count($item->entries) > 2), 'An action writes more entries than a page holds actions.');

        foreach ([null, new HistoryGrouper(extractor: new ChangeExtractor())] as $grouper) {
            $pages = [];
            $url = '/posts/'.$post->id;
            while (null !== $url) {
                $document = $this->render(['model' => $post, 'limit' => 2, 'grouper' => $grouper], $url);
                $pages[] = $document->querySelectorAll('[data-dh-auditor-action]')->length;
                $older = $document->querySelector('[data-dh-auditor-older]');
                $url = $older?->getAttribute('href');
            }

            $this->assertSame(7, array_sum($pages));
            $this->assertSame(array_fill(0, \count($pages) - 1, 2), \array_slice($pages, 0, -1), 'Every page but the last holds "limit" actions.');
        }
    }

    public function testCursorParameter(): void
    {
        [$actions, , $urls] = $this->walk(['model' => $this->post, 'limit' => 1, 'cursorParameter' => 'activity'], '/posts/1', 'activity');

        $this->assertSame(5, $actions);
        $this->assertCount(4, $urls);
        foreach ($urls as $url) {
            $this->assertStringNotContainsString('auditor_after', $url);
        }
    }

    public function testCursorAttribute(): void
    {
        $first = $this->render(['model' => $this->post, 'limit' => 1]);
        parse_str((string) parse_url((string) $this->one($first, '[data-dh-auditor-older]')->getAttribute('href'), PHP_URL_QUERY), $query);
        $this->assertIsString($query['auditor_after'] ?? null);

        $second = $this->render(['model' => $this->post, 'limit' => 1, 'after' => $query['auditor_after']]);
        $this->assertSame(
            $this->firstCursor($this->render(['model' => $this->post, 'limit' => 1], '/posts/1?'.http_build_query($query))),
            $this->firstCursor($second),
            'The second page.',
        );
        $this->assertNotSame($this->firstCursor($first), $this->firstCursor($second));
    }

    public function testAnInvalidCursorAttributeIsAnError(): void
    {
        $this->expectException(ViewException::class);
        $this->expectExceptionMessage('Invalid history cursor "nope".');

        $this->render(['model' => $this->post, 'after' => 'nope']);
    }

    public function testAnInvalidPageSizeIsAnError(): void
    {
        $this->expectException(ViewException::class);
        $this->expectExceptionMessage('The page size must be at least 1.');

        $this->render(['model' => $this->post, 'limit' => 0]);
    }

    public function testAnInvalidCursorShowsTheFirstPage(): void
    {
        $document = $this->render(['model' => $this->post, 'limit' => 1, 'with' => [new Note('newest', '9999')]], '/posts/1?auditor_after=nope');

        $this->assertCount(1, $document->querySelectorAll('[data-dh-auditor-older]'));
        $this->assertSame('note:newest', mb_trim((string) $this->one($document, '[data-dh-auditor-element]')->textContent), 'With the elements of the first page.');
        $this->assertSame($this->firstCursor($this->render(['model' => $this->post, 'limit' => 1])), $this->firstCursor($document));
    }

    public function testACursorThatIsNotAStringIsIgnored(): void
    {
        $document = $this->render(['model' => $this->post, 'limit' => 1], '/posts/1?auditor_after[]=nope');

        $this->assertSame($this->firstCursor($this->render(['model' => $this->post, 'limit' => 1])), $this->firstCursor($document));
    }

    public function testNoElementPastTheEndOfTheHistory(): void
    {
        $cursor = $this->reader()->createRootQuery(Post::class, $this->post->id)->fetch(1_000)->lastCursor;
        $this->assertIsString($cursor);

        $document = $this->render(['model' => $this->post, 'with' => [new Note('oldest', '0000'), new Note('newest', '9999')]], '/posts/1?'.http_build_query(['auditor_after' => $cursor]));

        $this->assertCount(0, $document->querySelectorAll('[data-dh-auditor-action]'));
        $this->assertCount(0, $document->querySelectorAll('[data-dh-auditor-element]'), 'They were shown on the previous pages.');
    }

    public function testOlderLinkUnderABasePath(): void
    {
        $request = Request::create('http://localhost/app/index.php/posts/1', server: ['SCRIPT_NAME' => '/app/index.php', 'SCRIPT_FILENAME' => '/var/www/app/index.php']);

        $this->assertStringStartsWith('/app/index.php/posts/1?', (string) $this->one($this->render(['model' => $this->post, 'limit' => 1], $request), '[data-dh-auditor-older]')->getAttribute('href'));
    }

    /**
     * Livewire renders its components again through an endpoint of its own: the link is relative to the page of the
     * reader, the other parameters of that page kept.
     *
     * @param string $older the "older" link without its cursor
     */
    #[TestWith(['http://localhost/posts/1?tab=history&auditor_after=x', '?tab=history&'])]
    #[TestWith(['http://localhost/posts/1', '?'])]
    #[TestWith(['http://', '?'])]
    #[TestWith([null, '?'])]
    public function testOlderLinkOfALivewireComponent(?string $referer, string $older): void
    {
        $request = Request::create('http://localhost/livewire-1234/update?x=1', 'POST');
        $request->headers->set('X-Livewire', '1');
        if (null !== $referer) {
            $request->headers->set('Referer', $referer);
        }

        $href = (string) $this->one($this->render(['model' => $this->post, 'limit' => 1], $request), '[data-dh-auditor-older]')->getAttribute('href');

        $this->assertStringStartsWith($older.'auditor_after=', $href);
        $this->assertSame(1, mb_substr_count($href, 'auditor_after'));
    }

    /**
     * The page of a Livewire component is the one its "after" attribute gives: a cursor of the Referer may be the one of
     * another record.
     */
    public function testALivewireComponentDoesNotReadTheCursorOfTheReferer(): void
    {
        $first = $this->render(['model' => $this->post, 'limit' => 1]);
        $request = Request::create('http://localhost/livewire-1234/update', 'POST');
        $request->headers->set('X-Livewire', '1');
        $request->headers->set('Referer', 'http://localhost'.$this->one($first, '[data-dh-auditor-older]')->getAttribute('href'));

        $this->assertSame($this->firstCursor($first), $this->firstCursor($this->render(['model' => $this->post, 'limit' => 1], $request)));
    }

    public function testElementsAloneWithoutHistory(): void
    {
        $notes = [new Note('a', '0001'), new Note('b', '0002')];

        $document = $this->render(['model' => new Post(['title' => 'Draft']), 'with' => $notes]);
        $this->assertSame(['note:b', 'note:a'], $this->elements($document), 'Not saved yet: the elements, most recent first.');
        $this->assertNull($this->firstCursor($document));
        $this->assertSame('', $this->one($document, 'section')->getAttribute('data-dh-auditor-history'));
        $this->assertStringNotContainsString('Open in the viewer', (string) $document->body?->textContent);

        $user = new User(['email' => 'jane@example.com']);
        $user->id = 42;

        $document = $this->render(['model' => $user]);
        $this->assertStringContainsString('No activity yet.', (string) $document->body?->textContent, 'Not audited.');
        $this->assertSame('', $this->one($document, 'section')->getAttribute('data-dh-auditor-history'));

        $post = new Post(['title' => 'Draft'])->setKeyType('string');
        $post->id = '';

        $document = $this->render(['model' => $post]);
        $this->assertStringContainsString('No activity yet.', (string) $document->body?->textContent, 'An empty key.');
        $this->assertSame('', $this->one($document, 'section')->getAttribute('data-dh-auditor-history'));
    }

    #[DefineEnvironment('skipTheDisabledPosts')]
    public function testNoHistoryForAModelWithoutAuditTable(): void
    {
        $document = $this->render(['model' => new Post(['title' => 'Draft'])->forceFill(['id' => 1])]);

        $this->assertSame('', $this->one($document, 'section')->getAttribute('data-dh-auditor-history'));
        $this->assertStringContainsString('No activity yet.', (string) $document->body?->textContent);
    }

    #[DefineEnvironment('restrictThePostsToAuditors')]
    public function testNoHistoryWhenItCannotBeViewed(): void
    {
        $document = $this->render(['model' => $this->post, 'with' => [new Note('a', '0001')]]);

        $this->assertCount(0, $document->querySelectorAll('[data-dh-auditor-action]'));
        $this->assertCount(1, $document->querySelectorAll('[data-dh-auditor-element]'), 'The elements of the application are still shown.');
        $this->assertStringNotContainsString('Open in the viewer', (string) $document->body?->textContent);
        $this->assertNull($this->firstCursor($document));

        $user = new User(['email' => 'jane@example.com']);
        $user->id = 42;
        $this->actingAs($user);
        Gate::define('auditor', static fn (): bool => true);
        $this->assertCount(5, $this->render(['model' => $this->post])->querySelectorAll('[data-dh-auditor-action]'));
    }

    public function testNoLinkToTheViewerWhenItIsUnavailable(): void
    {
        // the viewer is unavailable while the auditor is disabled
        $this->app->make(Auditor::class)->getConfiguration()->disable();
        $document = $this->render(['model' => $this->post, 'details' => true]);

        $this->assertCount(5, $document->querySelectorAll('[data-dh-auditor-action]'));
        $this->assertCount(0, $document->querySelectorAll('section a'), 'No author, action, object or viewer link.');
        $this->assertStringNotContainsString('Open in the viewer', (string) $document->body?->textContent);
    }

    #[DefineEnvironment('disableTheViewer')]
    public function testNoLinkToTheViewerWhenItIsDisabled(): void
    {
        $document = $this->render(['model' => $this->post]);

        $this->assertCount(5, $document->querySelectorAll('[data-dh-auditor-action]'));
        $this->assertStringNotContainsString('Open in the viewer', (string) $document->body?->textContent);
    }

    #[DefineEnvironment('breakTheReadScope')]
    public function testAnErrorOfTheApplicationIsNotHidden(): void
    {
        $this->expectException(ViewException::class);
        $this->expectExceptionMessage('Broken read scope.');

        $this->render(['model' => $this->post]);
    }

    public function testDetails(): void
    {
        $this->assertCount(5, $this->render(['model' => $this->post, 'details' => true])->querySelectorAll('[data-dh-auditor-details]'));
        $this->assertCount(0, $this->render(['model' => $this->post, 'details' => 'viewAuditDetails'])->querySelectorAll('[data-dh-auditor-details]'), 'An ability the reader is not granted.');

        // an attribute without colon is a string: "true" and "false" are not abilities
        $html = Blade::render('<x-auditor::history :model="$model" details="true" /><x-auditor::history :model="$model" details="false" />', ['model' => $this->post]);
        $this->assertSame(5, mb_substr_count($html, 'data-dh-auditor-details'));

        Gate::define('viewAuditDetails', static fn (?User $user): bool => true);
        $this->assertCount(5, $this->render(['model' => $this->post, 'details' => 'viewAuditDetails'])->querySelectorAll('[data-dh-auditor-details]'), 'An ability the reader is granted.');
    }

    public function testGrouper(): void
    {
        $document = $this->render(['model' => $this->post, 'limit' => 1, 'grouper' => new HistoryGrouper(static fn (Entry $entry): string => 'everything')]);

        $this->assertCount(1, $document->querySelectorAll('[data-dh-auditor-action]'));
        $this->assertCount(0, $document->querySelectorAll('[data-dh-auditor-older]'), 'The page holds the whole action, whatever the limit.');
    }

    public function testWithoutTheAttachedModels(): void
    {
        $entities = function (array $props): string {
            $entities = [];
            foreach ($this->render($props)->querySelectorAll('[data-dh-auditor-action]') as $li) {
                $entities[] = (string) $li->getAttribute('data-dh-auditor-entities');
            }

            return implode(' ', $entities);
        };

        $this->assertStringContainsString(RootedNote::class, $entities(['model' => $this->post]), 'The notes are part of the history of their post.');
        $this->assertStringNotContainsString(RootedNote::class, $entities(['model' => $this->post, 'attached' => false]));
        $this->assertStringContainsString(Post::class, $entities(['model' => $this->post, 'attached' => false]));
    }

    public function testAnActionOnAnAttachedObjectNamesIt(): void
    {
        $document = $this->render(['model' => $this->post]);

        $notes = [];
        foreach ($document->querySelectorAll('[data-dh-auditor-action]') as $li) {
            if (RootedNote::class === $li->getAttribute('data-dh-auditor-entities')) {
                $notes[] = (string) $li->textContent;
            }
        }

        $this->assertCount(2, $notes);
        $this->assertStringContainsString('on RootedNote “#1”', $notes[0], 'A change of an attached object alone names it.');
        $this->assertStringNotContainsString('on Post', (string) $this->one($document, 'section')->textContent, 'The object of the history is not named.');
    }

    public function testElementsImplementTheInterface(): void
    {
        $this->expectException(ViewException::class);
        $this->expectExceptionMessage('The elements of the <x-auditor::history> component implement DH\AuditorLaravel\History\HistoryElementInterface, string given.');

        $this->render(['model' => $this->post, 'with' => ['a comment']]);
    }

    public function testElementView(): void
    {
        $document = $this->render(['model' => $this->post, 'with' => [new Note('custom', '9999')], 'elementView' => 'fixtures::note']);

        $this->assertSame('custom', $this->one($document, '[data-dh-auditor-element] em')->textContent);
    }

    public function testAnHtmlableElementRendersItsHtml(): void
    {
        $document = $this->render(['model' => $this->post, 'with' => [new HtmlNote('<strong>Bold</strong>', '9999'), new Note('<b>escaped</b>', '8888')]]);

        $this->assertSame('Bold', $this->one($document, '[data-dh-auditor-element] strong')->textContent);
        $this->assertCount(0, $document->querySelectorAll('[data-dh-auditor-element] b'), 'The text of an element is escaped.');
        $this->assertSame(['Bold', 'note:<b>escaped</b>'], $this->elements($document));
    }

    public function testTitleAndEmptySlots(): void
    {
        $html = Blade::render(<<<'BLADE'
            <x-auditor::history :model="$model">
                <x-slot:title>Changes</x-slot:title>
                <x-slot:empty>Nothing to see.</x-slot:empty>
            </x-auditor::history>
            BLADE, ['model' => new Post(['title' => 'Draft'])]);
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);

        $this->assertSame('Changes', mb_trim((string) $this->one($document, 'h2')->textContent));
        $this->assertSame('Nothing to see.', mb_trim((string) $this->one($document, 'p')->textContent));
    }

    public function testFirstCursorProperty(): void
    {
        $component = new History($this->post);
        $this->assertNull($component->firstCursor);

        $component->render();

        $this->assertSame($this->reader()->createRootQuery(Post::class, $this->post->id)->fetch(1)->firstCursor, $component->firstCursor);
    }

    protected function auditPostsAndNotes(Application $app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('auditor.viewer', ['enabled' => true, 'middleware' => ['web']]);
        $app['config']->set('auditor.entities', [Post::class => [], RootedNote::class => []]);
    }

    protected function restrictThePostsToAuditors(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['roles' => ['view' => ['auditor']]], RootedNote::class => []]);
    }

    protected function skipTheDisabledPosts(Application $app): void
    {
        $app['config']->set('auditor.skip_disabled_entities', true);
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => false], RootedNote::class => []]);
    }

    protected function disableTheViewer(Application $app): void
    {
        $app['config']->set('auditor.viewer', false);
    }

    protected function breakTheReadScope(Application $app): void
    {
        $app['config']->set('auditor.read_scope', static function (): never {
            throw new \RuntimeException('Broken read scope.');
        });
    }

    /**
     * Renders the component in the page $request (or $url).
     *
     * @param array<string, mixed> $props
     */
    private function render(array $props, Request|string $request = '/posts/1'): HTMLDocument
    {
        $this->app->instance('request', $request instanceof Request ? $request : Request::create($request));

        $attributes = '';
        foreach (array_keys($props) as $name) {
            $attributes .= \sprintf(' :%s="$props[\'%s\']"', mb_strtolower((string) preg_replace('/[A-Z]/', '-$0', $name)), $name);
        }

        return HTMLDocument::createFromString(Blade::render('<x-auditor::history'.$attributes.' />', ['props' => $props]), LIBXML_NOERROR);
    }

    /**
     * Follows the "older" links from $url to the last page.
     *
     * @param array<string, mixed> $props
     *
     * @return array{int, list<string>, list<string>} actions, elements shown, URLs followed
     */
    private function walk(array $props, string $url, string $cursorParameter = 'auditor_after'): array
    {
        $actions = 0;
        $shown = [];
        $urls = [];
        for ($page = 0; null !== $url && $page < 50; ++$page) {
            $document = $this->render($props, $url);
            $actions += $document->querySelectorAll('[data-dh-auditor-action]')->length;
            array_push($shown, ...$this->elements($document));
            $url = $document->querySelector('[data-dh-auditor-older]')?->getAttribute('href');
            if (null !== $url) {
                $this->assertStringStartsWith(parse_url($urls[0] ?? $url, PHP_URL_PATH).'?', $url);
                $this->assertStringContainsString($cursorParameter.'=', $url);
                $urls[] = $url;
            }
        }

        return [$actions, $shown, $urls];
    }

    /**
     * @return list<string>
     */
    private function elements(HTMLDocument $document): array
    {
        $elements = [];
        foreach ($document->querySelectorAll('[data-dh-auditor-element]') as $li) {
            $elements[] = mb_trim((string) $li->textContent);
        }

        return $elements;
    }

    private function one(HTMLDocument $document, string $selector): Element
    {
        $nodes = $document->querySelectorAll($selector);
        $this->assertCount(1, $nodes, $selector);
        $node = $nodes->item(0);
        $this->assertInstanceOf(Element::class, $node);

        return $node;
    }

    private function firstCursor(HTMLDocument $document): ?string
    {
        return $this->one($document, 'section')->getAttribute('data-dh-auditor-first-cursor');
    }

    private function reader(): Reader
    {
        $reader = $this->app->make(Reader::class);
        $this->assertInstanceOf(Reader::class, $reader);

        return $reader;
    }

    /**
     * @return list<Entry>
     */
    private function entries(?Post $post = null): array
    {
        return $this->reader()->createRootQuery(Post::class, ($post ?? $this->post)->id)->fetch(1_000)->entries;
    }

    /**
     * @return list<HistoryItem>
     */
    private function items(): array
    {
        $items = HistoryGrouper::byTransaction($this->entries());
        $this->assertCount(5, $items);

        return $items;
    }
}
