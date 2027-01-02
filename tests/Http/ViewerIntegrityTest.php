<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Http;

use DH\Auditor\Auditor;
use DH\Auditor\Integrity\IntegrityStatus;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Integrity\SignatureStatus;
use DH\Auditor\Integrity\VerificationRecord;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use DH\AuditorLaravel\Viewer\IntegrityStatuses;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Integrity of the chained audit tables in the viewer: tables of the home page, panel of the model stream, sealed
 * actions.
 *
 * @internal
 */
#[CoversClass(IntegrityStatuses::class)]
#[DefineEnvironment('chainThePosts')]
final class ViewerIntegrityTest extends TestCase
{
    private const string POST_URL = '/audit/DH-AuditorLaravel-Tests-Fixtures-Post';

    private const string USER_URL = '/audit/DH-AuditorLaravel-Tests-Fixtures-User';

    private static ?KeyPair $keyPair = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        DB::connection('testing')->getSchemaBuilder()->create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('email');
            $table->timestamps();
        });
        $this->artisan('audit:schema:update')->assertExitCode(0);

        $post = Post::create(['title' => 'First', 'body' => 'One']);
        $post->update(['title' => 'First, again']);
        Post::create(['title' => 'Second', 'body' => 'Two']);
        User::create(['email' => 'dana@example.com']);
    }

    protected function tearDown(): void
    {
        $schema = DB::connection('testing')->getSchemaBuilder();
        foreach (['posts_audit', 'users_audit', 'users', 'audit_chain', 'audit_checkpoint', 'audit_verification'] as $table) {
            $schema->dropIfExists($table);
        }
        $this->dropPostTable();
        parent::tearDown();
    }

    public function testTheHomePageListsTheChainedTables(): void
    {
        $tables = $this->page('/audit')->querySelectorAll('[data-dh-auditor-integrity-table]');
        $this->assertSame(['posts_audit'], \array_map(static fn (Element $node): ?string => $node->getAttribute('data-dh-auditor-integrity-table'), iterator_to_array($tables)), 'the users are not chained');
        $table = $tables->item(0);
        $this->assertInstanceOf(Element::class, $table);
        $this->assertSame('not_verified', $table->querySelector('[data-dh-auditor-integrity]')?->getAttribute('data-dh-auditor-integrity'));
        $this->assertStringContainsString('Last verification never', self::text($table));
        $this->assertStringContainsString('Last seal never', self::text($table));
        $this->assertStringContainsString('3 entries since', self::text($table));

        $this->manager()->recordVerification($this->manager()->verify('posts_audit'));

        $table = $this->page('/audit')->querySelector('[data-dh-auditor-integrity-table]');
        $this->assertInstanceOf(Element::class, $table);
        $this->assertSame('verified', $table->querySelector('[data-dh-auditor-integrity]')?->getAttribute('data-dh-auditor-integrity'));
        $this->assertStringContainsString('no violation · 3 entries verified', self::text($table));
    }

    public function testAFailedVerificationIsShown(): void
    {
        DB::connection('testing')->table('posts_audit')->where('id', 2)->update(['blame_id' => 'someone else']);
        $this->manager()->recordVerification($this->manager()->verify('posts_audit'));

        $panel = $this->page(self::POST_URL)->querySelector('[data-dh-auditor-integrity-panel]');

        $this->assertInstanceOf(Element::class, $panel);
        $this->assertSame('failed', $panel->querySelector('[data-dh-auditor-integrity]')?->getAttribute('data-dh-auditor-integrity'));
        $this->assertStringContainsString('1 violation', self::text($panel));
        $this->assertStringContainsString('modified_entry × 1', self::text($panel));
    }

    public function testTheActionsCoveredByTheLastSealAreMarked(): void
    {
        $this->manager()->recordVerification($this->manager()->verify('posts_audit'));
        $this->manager()->seal('posts_audit');
        // then a change written after the seal
        Post::query()->firstOrFail()->update(['title' => 'Changed after the seal']);

        $page = $this->page(self::POST_URL);

        $sealed = \array_map(static fn (Element $row): bool => $row->querySelector('[data-dh-auditor-sealed]') instanceof Element, iterator_to_array($page->querySelectorAll('[data-dh-auditor-action]')));
        $this->assertSame([false, true, true, true], $sealed, 'the most recent action was written after the seal');
        $panel = $page->querySelector('[data-dh-auditor-integrity-panel]');
        $this->assertInstanceOf(Element::class, $panel);
        $this->assertStringContainsString('1 entry since', self::text($panel));
        // and on the home page
        $this->assertCount(3, $this->page('/audit')->querySelectorAll('[data-dh-auditor-sealed]'));
    }

    public function testAModelThatIsNotChainedHasNoPanel(): void
    {
        $this->assertCount(0, $this->page(self::USER_URL)->querySelectorAll('[data-dh-auditor-integrity-panel]'));
    }

    public function testAChangedRecordIsNotTrusted(): void
    {
        DB::connection('testing')->table('posts_audit')->where('id', 2)->update(['blame_id' => 'someone else']);
        $this->manager()->recordVerification($this->manager()->verify('posts_audit'));
        // the failure of the record hidden
        DB::connection('testing')->table('audit_verification')->update(['valid' => true, 'violation_count' => 0]);

        $panel = $this->page(self::POST_URL)->querySelector('[data-dh-auditor-integrity-panel]');

        $this->assertInstanceOf(Element::class, $panel);
        $this->assertSame('untrusted', $panel->querySelector('[data-dh-auditor-integrity]')?->getAttribute('data-dh-auditor-integrity'));
        $this->assertStringContainsString('may have been changed', self::text($panel));
    }

    /**
     * Each state has its badge, a late verification its warning.
     */
    #[TestWith([null, SignatureStatus::Unsigned, false, 'not_verified', 'dh:bg-dh-muted', 'Not verified'])]
    #[TestWith([true, SignatureStatus::Valid, false, 'verified', 'dh:bg-dh-create', 'Verified'])]
    #[TestWith([true, SignatureStatus::Valid, true, 'verified late', 'dh:bg-dh-warning', 'Verified · Late'])]
    #[TestWith([false, SignatureStatus::Valid, false, 'failed', 'dh:bg-dh-delete', 'Violations'])]
    #[TestWith([false, SignatureStatus::Valid, true, 'failed late', 'dh:bg-dh-delete', 'Violations · Late'])]
    #[TestWith([true, SignatureStatus::Invalid, false, 'untrusted', 'dh:bg-dh-warning', 'Untrusted record'])]
    #[TestWith([true, SignatureStatus::UnknownKey, false, 'untrusted', 'dh:bg-dh-warning', 'Untrusted record'])]
    public function testEachStateHasItsBadge(?bool $valid, SignatureStatus $signature, bool $late, string $state, string $tone, string $label): void
    {
        $record = null === $valid ? null : new VerificationRecord('posts_audit', new \DateTimeImmutable(), $valid, $valid ? 0 : 1, 3, 3, str_repeat('0', 64));

        $html = view('auditor::audit.partials.integrity.badge', ['status' => new IntegrityStatus(Post::class, 'posts_audit', $record, $signature), 'late' => $late])->render();
        $badge = HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR)->querySelector('[data-dh-auditor-integrity]');

        $this->assertInstanceOf(Element::class, $badge);
        $this->assertSame($state, $badge->getAttribute('data-dh-auditor-integrity'));
        $this->assertStringContainsString($tone, (string) $badge->getAttribute('class'));
        $this->assertSame($label, self::text($badge));
        $this->assertSame($late, str_contains((string) $badge->getAttribute('title'), 'older than two runs'));
    }

    public function testTheCountsAreFormattedInTheLocale(): void
    {
        $record = new VerificationRecord('posts_audit', new \DateTimeImmutable(), false, 1_234, 12_345, 3, str_repeat('0', 64));

        $html = view('auditor::audit.partials.integrity.facts', ['status' => new IntegrityStatus(Post::class, 'posts_audit', $record, SignatureStatus::Valid, unsealedEntries: 2_345)])->render();
        $text = (string) HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR)->body?->textContent;

        $this->assertStringContainsString('1,234 violations', $text);
        $this->assertStringContainsString('12,345 entries verified', $text);
        $this->assertStringContainsString('2,345 entries since', $text);
    }

    #[DefineEnvironment('verifyDaily')]
    public function testALateVerificationIsShown(): void
    {
        $this->manager()->recordVerification($this->manager()->verify('posts_audit'));
        DB::connection('testing')->table('audit_verification')->update(['verified_at' => '2020-01-01 00:00:00']);

        $badge = $this->page(self::POST_URL)->querySelector('[data-dh-auditor-integrity-panel] [data-dh-auditor-integrity]');

        $this->assertInstanceOf(Element::class, $badge);
        $this->assertSame('verified late', $badge->getAttribute('data-dh-auditor-integrity'));
        $this->assertStringContainsString('older than two runs', (string) $badge->getAttribute('title'));
    }

    #[DefineEnvironment('verifyDaily')]
    #[DefineEnvironment('scheduleInParis')]
    public function testTheVerifyScheduleIsReadInTheScheduleTimezone(): void
    {
        $statuses = $this->app->make(IntegrityStatuses::class);
        $this->assertInstanceOf(IntegrityStatuses::class, $statuses);
        // 3:00 in Paris, 2:00 UTC in winter: the runs missed are those of January 2nd and 3rd, 2:00 UTC,
        // once the one of the 4th starts
        $status = new IntegrityStatus(Post::class, 'posts_audit', new VerificationRecord('posts_audit', new \DateTimeImmutable('2026-01-01 02:00:00', new \DateTimeZone('UTC')), true, 0, 1, 1, str_repeat('0', 64)));

        $this->assertFalse($statuses->isLate($status, new \DateTimeImmutable('2026-01-02 12:00:00', new \DateTimeZone('UTC'))));
        $this->assertTrue($statuses->isLate($status, new \DateTimeImmutable('2026-01-04 02:00:01', new \DateTimeZone('UTC'))));
    }

    #[DefineEnvironment('verifyDaily')]
    #[DefineEnvironment('scheduleInParisAsAZone')]
    public function testTheScheduleTimezoneMayBeAZone(): void
    {
        $statuses = $this->app->make(IntegrityStatuses::class);
        $this->assertInstanceOf(IntegrityStatuses::class, $statuses);
        $status = new IntegrityStatus(Post::class, 'posts_audit', new VerificationRecord('posts_audit', new \DateTimeImmutable('2026-01-01 02:00:00', new \DateTimeZone('UTC')), true, 0, 1, 1, str_repeat('0', 64)));

        // due at 2:00 UTC, not 3:00 UTC
        $this->assertTrue($statuses->isLate($status, new \DateTimeImmutable('2026-01-04 02:30:00', new \DateTimeZone('UTC'))));
    }

    #[DefineEnvironment('hideTheIntegrity')]
    public function testTheIntegrityCanBeHidden(): void
    {
        $this->manager()->recordVerification($this->manager()->verify('posts_audit'));
        $this->manager()->seal('posts_audit');

        $this->assertSame([], $this->app->make(IntegrityStatuses::class)->all());
        $this->assertSame($this->app->make(IntegrityStatuses::class), $this->app->make(IntegrityStatuses::class));
        $this->assertCount(0, $this->page('/audit')->querySelectorAll('[data-dh-auditor-integrity-table], [data-dh-auditor-sealed]'));
        $this->assertCount(0, $this->page(self::POST_URL)->querySelectorAll('[data-dh-auditor-integrity-panel], [data-dh-auditor-sealed]'));
    }

    #[DefineEnvironment('verifyDaily')]
    #[DefineEnvironment('recordNothing')]
    public function testAVerificationThatRecordsNothingIsNeverLate(): void
    {
        $statuses = $this->app->make(IntegrityStatuses::class);
        $this->assertInstanceOf(IntegrityStatuses::class, $statuses);
        // a record of audit:verify run by hand, long ago
        $status = new IntegrityStatus(Post::class, 'posts_audit', new VerificationRecord('posts_audit', new \DateTimeImmutable('2026-01-01 02:00:00', new \DateTimeZone('UTC')), true, 0, 1, 1, str_repeat('0', 64)));

        $this->assertFalse($statuses->isLate($status, new \DateTimeImmutable('2026-02-01 00:00:00', new \DateTimeZone('UTC'))));
    }

    #[DefineEnvironment('chainNothing')]
    public function testNothingIsShownWithoutIntegrity(): void
    {
        $this->assertSame([], $this->app->make(IntegrityStatuses::class)?->all());
        $this->assertCount(0, $this->page('/audit')->querySelectorAll('[data-dh-auditor-integrity-tables]'));
    }

    #[DefineEnvironment('chainThePostsAlone')]
    public function testAModelChainedAloneIsShown(): void
    {
        $this->manager()->recordVerification($this->manager()->verify('posts_audit'));

        $this->assertCount(1, $this->page('/audit')->querySelectorAll('[data-dh-auditor-integrity-table]'));
    }

    public function testNothingIsShownWhileTheVerificationTableIsMissing(): void
    {
        // the audit tables of a new version not updated yet
        DB::connection('testing')->getSchemaBuilder()->drop('audit_verification');

        $statuses = $this->app->make(IntegrityStatuses::class);
        $this->assertInstanceOf(IntegrityStatuses::class, $statuses);
        $this->assertSame([], $statuses->all());
        $this->assertNotInstanceOf(IntegrityStatus::class, $statuses->of(Post::class));
        $this->assertCount(0, $this->page('/audit')->querySelectorAll('[data-dh-auditor-integrity-tables]'));
        $this->assertCount(0, $this->page(self::POST_URL)->querySelectorAll('[data-dh-auditor-integrity-panel]'));
    }

    public function testNoStatusForAModelNotReadableNorWhenOff(): void
    {
        $statuses = new IntegrityStatuses($this->app->make(Reader::class));
        $this->assertInstanceOf(IntegrityStatus::class, $statuses->of(Post::class));
        $this->assertNull($statuses->of('App\Models\Unknown'), 'not audited');
        $this->assertNull(new IntegrityStatuses($this->app->make(Reader::class), enabled: false)->of(Post::class), 'off');

        $this->app->make(Auditor::class)->getConfiguration()->setRoleChecker(static fn (string $entity): bool => Post::class !== $entity);
        $this->assertNull($statuses->of(Post::class), 'not readable');
    }

    protected function chainThePosts(Application $app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('auditor.viewer', ['enabled' => true, 'middleware' => ['web']]);
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true], User::class => ['enabled' => true, 'integrity' => false]]);
        $app['config']->set('auditor.integrity', ['enabled' => true, 'signing_key' => self::keyPair()->secretKey]);
    }

    protected function scheduleInParis(Application $app): void
    {
        $app['config']->set('app.schedule_timezone', 'Europe/Paris');
    }

    protected function scheduleInParisAsAZone(Application $app): void
    {
        $app['config']->set('app.schedule_timezone', new \DateTimeZone('Europe/Paris'));
    }

    protected function verifyDaily(Application $app): void
    {
        $app['config']->set('auditor.integrity.verify.schedule', '0 3 * * *');
        // an unsigned record, which the test dates back (a signed one would no longer verify)
        $app['config']->set('auditor.integrity.signing_key', null);
    }

    protected function hideTheIntegrity(Application $app): void
    {
        $app['config']->set('auditor.viewer.integrity', false);
    }

    protected function recordNothing(Application $app): void
    {
        $app['config']->set('auditor.integrity.verify.record', false);
    }

    protected function chainThePostsAlone(Application $app): void
    {
        $app['config']->set('auditor.integrity.enabled', false);
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true, 'integrity' => true], User::class => ['enabled' => true]]);
    }

    protected function chainNothing(Application $app): void
    {
        $app['config']->set('auditor.integrity', false);
    }

    private function page(string $url): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $this->get($url)->assertOk()->getContent(), LIBXML_NOERROR);
    }

    private static function text(Element $element): string
    {
        return mb_trim((string) preg_replace('/\s+/u', ' ', (string) $element->textContent));
    }

    private function manager(): IntegrityManager
    {
        return new IntegrityManager($this->app->make(EloquentProvider::class));
    }

    private static function keyPair(): KeyPair
    {
        return self::$keyPair ??= KeyPair::generate();
    }
}
