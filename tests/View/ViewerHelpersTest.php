<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\View;

use DH\Auditor\History\ChangeKind;
use DH\Auditor\User\User as CoreUser;
use DH\AuditorLaravel\History\Fragment;
use DH\AuditorLaravel\History\Phrase;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use DH\AuditorLaravel\View\ViewerHelpers;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Gate;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The helpers given to the views as $auditor, as the Twig extensions of auditor-bundle.
 *
 * @internal
 */
#[CoversClass(ViewerHelpers::class)]
#[DefineEnvironment('auditThePosts')]
final class ViewerHelpersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        $this->artisan('audit:schema:update')->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        $this->app->make('db')->connection('testing')->getSchemaBuilder()->dropIfExists('posts_audit');
        $this->dropPostTable();
        parent::tearDown();
    }

    public function testTheLayoutIsTheConfiguredOne(): void
    {
        $this->assertSame('auditor::layout', $this->helpers()->layout());

        config()->set('auditor.viewer', ['enabled' => true, 'layout' => 'layouts.audit']);
        $this->assertSame('layouts.audit', $this->helpers()->layout());
    }

    public function testTimeAgo(): void
    {
        $helpers = $this->helpers();

        $this->assertSame('30 seconds ago', $helpers->timeAgo(new \DateTimeImmutable('-30 seconds')));
        $this->assertSame('5 minutes ago', $helpers->timeAgo(new \DateTimeImmutable('-5 minutes')));
        $this->assertSame('1 hour ago', $helpers->timeAgo(new \DateTimeImmutable('-61 minutes')));
        $this->assertSame('3 days ago', $helpers->timeAgo(new \DateTimeImmutable('-3 days')));

        $this->app->setLocale('fr');
        $this->assertSame('il y a 5 minutes', $helpers->timeAgo(new \DateTimeImmutable('-5 minutes')));
    }

    public function testTimeAgoFallsBackToADateOfTheLocale(): void
    {
        $helpers = $this->helpers();
        $old = new \DateTimeImmutable('2026-03-04 15:16:00', new \DateTimeZone('Europe/Paris'));

        $this->assertSame($helpers->formatDateTime($old), $helpers->timeAgo($old), 'More than a week ago.');
        $future = new \DateTimeImmutable('+1 day');
        $this->assertSame($helpers->formatDateTime($future), $helpers->timeAgo($future), 'In the future.');

        $english = $helpers->timeAgo($old);
        $this->app->setLocale('fr');
        $this->assertNotSame($english, $helpers->timeAgo($old), 'The date follows the locale.');
    }

    public function testFormatsDatesInTheLocaleAndTimezoneOfTheDate(): void
    {
        $helpers = $this->helpers();
        $date = new \DateTimeImmutable('2026-03-04 15:16:00', new \DateTimeZone('Europe/Paris'));

        $this->assertSame('Mar 4, 2026, 3:16 PM', $this->normalizeSpaces($helpers->formatDateTime($date)));
        $this->assertSame('March 4, 2026', $helpers->formatDate($date, 'long'));
        $this->assertSame('3:16 PM', $this->normalizeSpaces($helpers->formatTime($date)));

        $this->app->setLocale('fr');
        $this->assertSame('4 mars 2026', $helpers->formatDate($date, 'long'));
        $this->assertSame('15:16', $helpers->formatTime($date));
    }

    public function testFormatsNumbersInTheLocale(): void
    {
        $helpers = $this->helpers();

        $this->assertSame('10,000', $helpers->formatNumber(10_000));
        $this->app->setLocale('de');
        $this->assertSame('10.000', $helpers->formatNumber(10_000));
    }

    public function testRefusesAnUnknownDateFormat(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown date format "huge".');

        $this->helpers()->formatDateTime(new \DateTimeImmutable(), 'huge');
    }

    public function testRefusesAnUnknownTimeFormat(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown time format "huge".');

        $this->helpers()->formatDateTime(new \DateTimeImmutable(), 'short', 'huge');
    }

    #[DataProvider('provideIsDiffLeafCases')]
    public function testIsDiffLeaf(mixed $node, bool $expected): void
    {
        $this->assertSame($expected, $this->helpers()->isDiffLeaf($node));
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function provideIsDiffLeafCases(): iterable
    {
        yield 'added value' => [['new' => 1], true];

        yield 'removed value' => [['old' => 1], true];

        yield 'changed value' => [['new' => 2, 'old' => 1], true];

        yield 'value set to null' => [['new' => null, 'old' => 1], true];

        yield 'object whose own key is "new"' => [['new' => ['new' => 1]], false];

        yield 'object with other keys' => [['new' => ['new' => 1], 'x' => ['new' => 2]], false];

        yield 'empty node' => [[], false];

        yield 'scalar' => ['new', false];

        yield 'null' => [null, false];
    }

    public function testNarrowPhrase(): void
    {
        $helpers = $this->helpers();
        $phrase = new Phrase(\array_map(static fn (string $text): Fragment => Fragment::of([$text]), ['changed a', 'changed b', 'changed c', 'changed d', 'changed e']));

        $full = (string) $helpers->phrase($phrase);
        $short = (string) $helpers->phrase($helpers->shorten($phrase, 3));
        $this->assertNotSame($full, $short);

        $narrow = (string) $helpers->phraseNarrow($phrase, 3);
        $this->assertSame(1, preg_match('#^(.*)<span class="dh:hidden dh:sm:inline">(.*)</span><span class="dh:sm:hidden">(.*)</span>$#sD', mb_rtrim($narrow), $matches), $narrow);
        $this->assertSame($full, $matches[1].$matches[2], 'From the sm breakpoint, the whole phrase.');
        $this->assertSame($short, $matches[1].$matches[3], 'Below it, the phrase as shorten() tells it.');

        $this->assertSame((string) $helpers->phrase($phrase), (string) $helpers->phraseNarrow($phrase, 5), 'A phrase of at most that many fragments is rendered as it is.');
    }

    public function testWordDiff(): void
    {
        $helpers = $this->helpers();

        $this->assertSame([['equal', 'a '], ['delete', 'b'], ['insert', 'c']], $helpers->wordDiff('a b', 'a c'));
        $this->assertSame([['insert', 'text']], $helpers->wordDiff(null, 'text'), 'From no value.');
        $this->assertNull($helpers->wordDiff(['a'], 'text'), 'Not a text.');
        $this->assertNull($helpers->wordDiff('text', 12), 'Not a text.');
    }

    #[DataProvider('provideTextChangeCases')]
    public function testTextChange(mixed $old, mixed $new, ?string $expectedMode): void
    {
        $change = $this->helpers()->textChange($old, $new);

        $this->assertSame($expectedMode, $change['mode'] ?? null);
    }

    /**
     * @return iterable<string, array{mixed, mixed, null|string}>
     */
    public static function provideTextChangeCases(): iterable
    {
        yield 'most of the text kept: the changed words inline' => ['Aut adipisci necessitatibus laudantium mollitia.', 'Aut adipisci necessitatibus laudantium mollitia - Revised Edition', 'inline'];

        yield 'short value replaced: old → new' => ['draft', 'published', 'replace'];

        yield 'long text rewritten: old above new' => ['Sit aliquid sequi quia distinctio odit quos consequatur debitis sunt provident.', 'Rerum quia fuga velit doloribus ea qui non dolores et quasi veritatis eaque.', 'stack'];

        yield 'from null: not a text change' => [null, 'text', null];

        yield 'to null: not a text change' => ['text', null, null];

        yield 'not texts' => [1, 2, null];
    }

    public function testTextChangeKeepsTheRunsOfTheWordDiff(): void
    {
        $this->assertSame(['mode' => 'replace', 'runs' => [['equal', 'a '], ['delete', 'b'], ['insert', 'c']]], $this->helpers()->textChange('a b', 'a c'));
    }

    #[DataProvider('provideValueTextCases')]
    public function testValueText(mixed $value, string $expected): void
    {
        $this->assertSame($expected, $this->helpers()->valueText($value));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function provideValueTextCases(): iterable
    {
        yield 'a text: no quotes' => ['published', 'published'];

        yield 'a text with inner spaces and accents' => ['Brouillon publié', 'Brouillon publié'];

        yield 'an empty text' => ['', '""'];

        yield 'a leading space' => [' draft', '" draft"'];

        yield 'a trailing line break' => ["draft\n", "\"draft\n\""];

        yield 'a text that looks like a number' => ['42', '"42"'];

        yield 'a text that looks like a decimal' => ['-1.5e3', '"-1.5e3"'];

        yield 'a text that looks like a boolean' => ['False', '"False"'];

        yield 'a text that looks like null' => ['null', '"null"'];

        yield 'a text that only starts with a number' => ['42 posts', '42 posts'];

        yield 'null' => [null, 'null'];

        yield 'a number' => [42, '42'];

        yield 'a boolean' => [false, 'false'];

        yield 'an array, as JSON' => [['label' => 'Violet', 'url' => 'https://example.com/é'], '{"label":"Violet","url":"https://example.com/é"}'];
    }

    public function testLastChanges(): void
    {
        $post = Post::create(['title' => 'First', 'body' => 'Body']);
        $post->update(['title' => 'Second']);

        $changes = $this->helpers()->lastChanges($post, ['title', 'body']);

        $this->assertSame(ChangeKind::Changed, $changes['title']?->kind);
        $this->assertSame('Second', $changes['title']->new);
        $this->assertSame('First', $changes['title']->old);
        $this->assertSame(ChangeKind::Created, $changes['body']?->kind);
        $this->assertSame('Body', $changes['body']->getValue('body'), 'An attribute never changed since: its creation.');
        $this->assertSame('Second', $this->helpers()->lastChange($post, 'title')?->new);
    }

    public function testNoLastChangeForAModelWithoutKeyNorAudits(): void
    {
        $this->assertSame(['title' => null], $this->helpers()->lastChanges(new Post(['title' => 'Unsaved']), ['title']));
        $this->assertNull($this->helpers()->lastChange(new User(), 'email'), 'A model that is not audited.');
    }

    #[DefineEnvironment('skipTheDisabledPosts')]
    public function testNoLastChangeForAModelWithoutAuditTable(): void
    {
        $post = new Post(['title' => 'Without audit table']);
        $post->id = 1;

        $this->assertSame(['title' => null], $this->helpers()->lastChanges($post, ['title']));
    }

    #[DefineEnvironment('restrictThePostsToAuditors')]
    public function testNoLastChangeWhenTheAuditsCannotBeViewed(): void
    {
        $post = Post::create(['title' => 'Secret']);
        $user = new User(['email' => 'jane@example.com']);
        $user->id = 42;
        $this->actingAs($user);

        $this->assertNull($this->helpers()->lastChange($post, 'title'));
        $this->assertFalse($this->helpers()->isViewable($post));

        Gate::define('auditor', static fn (): bool => true);
        $this->assertSame('Secret', $this->helpers()->lastChange($post, 'title')?->getValue('title'));
        $this->assertTrue($this->helpers()->isViewable(Post::class));
    }

    public function testUserClass(): void
    {
        $helpers = $this->helpers();

        $this->assertSame(User::class, $helpers->userClass(User::class));
        $this->assertNull($helpers->userClass(CoreUser::class), 'The class of the core user tells nothing.');
        $this->assertNull($helpers->userClass(''));
        $this->assertNull($helpers->userClass(null));
    }

    public function testFieldLabel(): void
    {
        $this->assertSame('Created at', $this->helpers()->fieldLabel(new Post(), 'created_at'));
        $this->assertSame('Title', $this->helpers()->fieldLabel(Post::class, 'title'));
    }

    protected function skipTheDisabledPosts(Application $app): void
    {
        $app['config']->set('auditor.skip_disabled_entities', true);
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => false]]);
    }

    protected function restrictThePostsToAuditors(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['roles' => ['view' => ['auditor']]]]);
    }

    protected function auditThePosts(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => []]);
    }

    private function helpers(): ViewerHelpers
    {
        return $this->app->make(ViewerHelpers::class);
    }

    private function normalizeSpaces(string $text): string
    {
        // ICU separates the time and its AM/PM marker with a narrow no-break space
        return (string) preg_replace('/\h/u', ' ', $text);
    }
}
