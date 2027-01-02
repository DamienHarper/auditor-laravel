<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Http;

use DH\Auditor\Auditor;
use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\AuditorLaravel\Http\Controllers\ExportController;
use DH\AuditorLaravel\Http\Middleware\AuthorizeViewer;
use DH\AuditorLaravel\Http\Middleware\EnsureAuditorIsEnabled;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\Roots\RootedNote;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;

/**
 * The export of the viewer.
 *
 * @internal
 */
#[CoversClass(ExportController::class)]
#[CoversClass(EnsureAuditorIsEnabled::class)]
#[DefineEnvironment('enableTheViewer')]
final class ExportControllerTest extends TestCase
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

    public function testEveryModelIsExportedAsNdjsonByDefault(): void
    {
        $post = Post::create(['title' => 'First']);
        $post->update(['title' => 'Second']);
        RootedNote::create(['body' => 'Note']);

        $response = $this->get('/audit/export')->assertOk();

        $this->assertSame('application/x-ndjson', $response->headers->get('Content-Type'));
        $this->assertSame('no', $response->headers->get('X-Accel-Buffering'));
        $this->assertMatchesRegularExpression('/^attachment; filename=audit-export-all-\d{8}-\d{6}\.ndjson$/', (string) $response->headers->get('Content-Disposition'));
        $rows = $this->ndjson($response);
        // model after model, most recent first
        $this->assertSame(
            [[Post::class, 'update'], [Post::class, 'insert'], [RootedNote::class, 'insert']],
            $this->entitiesAndTypes($rows),
        );
    }

    public function testTheHistoryOfAnObjectLinksToItsExport(): void
    {
        $post = Post::create(['title' => 'First']);

        $this->get('/audit/'.self::POST.'/'.$post->id)
            ->assertOk()
            ->assertSee('/audit/export?entity='.self::POST.'&amp;id='.$post->id.'"', false)
        ;
    }

    public function testJson(): void
    {
        Post::create(['title' => 'First']);
        Post::create(['title' => 'Second']);

        $response = $this->get('/audit/export?format=json')->assertOk();

        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertStringEndsWith('.json', (string) $response->headers->get('Content-Disposition'));
        $rows = json_decode((string) $response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($rows);
        $this->assertCount(2, $rows);
        $this->assertSame(['insert', 'insert'], array_column($rows, 'type'));
    }

    public function testCsv(): void
    {
        Post::create(['title' => 'First']);

        $response = $this->get('/audit/export?format=csv')->assertOk();

        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertStringEndsWith('.csv', (string) $response->headers->get('Content-Disposition'));
        $lines = explode("\n", mb_trim((string) $response->streamedContent()));
        $this->assertCount(2, $lines);
        $header = str_getcsv($lines[0], escape: '');
        $this->assertContains('type', $header);
        $this->assertContains('object_id', $header);
        $this->assertSame('insert', array_combine($header, str_getcsv($lines[1], escape: ''))['type']);
    }

    public function testOneModel(): void
    {
        Post::create(['title' => 'First']);
        RootedNote::create(['body' => 'Note']);

        $response = $this->get('/audit/export?entity='.self::POST)->assertOk();

        $this->assertMatchesRegularExpression('/^attachment; filename=audit-export-DH_AuditorLaravel_Tests_Fixtures_Post-\d{8}-\d{6}\.ndjson$/', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame([[Post::class, 'insert']], $this->entitiesAndTypes($this->ndjson($response)));
    }

    public function testFilters(): void
    {
        $first = $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'First']));
        $this->as(8, 'bob', static fn (): Post => Post::create(['title' => 'Second']));
        $first->update(['title' => 'Renamed']);

        $this->assertSame(['update', 'insert'], array_column($this->ndjson($this->get('/audit/export?id='.$first->id)), 'type'));
        $rows = $this->ndjson($this->get('/audit/export?blame_id=8'));
        $this->assertCount(1, $rows);
        $this->assertSame('8', (string) $rows[0]['blame_id']);
        $this->assertCount(3, $this->ndjson($this->get('/audit/export?from=2000-01-01&to=2999-12-31')));
        $this->assertSame([], $this->ndjson($this->get('/audit/export?to=2000-01-01')));
        $this->assertSame([], $this->ndjson($this->get('/audit/export?from=2999-01-01')));
    }

    #[DefineEnvironment('useAFarTimezone')]
    public function testTheDatesAreReadInTheAuditorTimezone(): void
    {
        Post::create(['title' => 'First']);
        // a minute ago in the auditor timezone (UTC+14): read in UTC, it would be 14 hours ahead
        $from = new \DateTimeImmutable('-1 minute', new \DateTimeZone('Pacific/Kiritimati'))->format('Y-m-d H:i:s');

        $this->assertCount(1, $this->ndjson($this->get('/audit/export?from='.urlencode($from))));
    }

    public function testAnonymize(): void
    {
        $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'First']));

        $row = $this->ndjson($this->get('/audit/export'))[0];
        $this->assertSame('7', (string) $row['blame_id']);
        $this->assertSame('alice', $row['blame_user']);

        $row = $this->ndjson($this->get('/audit/export?anonymize=1'))[0];
        $this->assertNull($row['blame_id']);
        $this->assertNull($row['blame_user']);
        $this->assertNull($row['ip']);
    }

    #[TestWith(['format=xml'])]
    #[TestWith(['format[]=csv'])]
    #[TestWith(['from=yesterday-ish'])]
    #[TestWith(['to=not-a-date'])]
    #[TestWith(['from=2026-02-02&to=2026-02-01'])]
    public function testInvalidParametersAreRefused(string $query): void
    {
        $this->get('/audit/export?'.$query)->assertBadRequest();
    }

    public function testAModelThatIsNotAuditedIsNotFound(): void
    {
        $this->get('/audit/export?entity=App-Models-Unknown')->assertNotFound();
        $this->get('/audit/export?entity=DH-AuditorLaravel-Tests-Fixtures-User')->assertNotFound();
    }

    #[DefineEnvironment('skipTheDisabledPosts')]
    public function testAModelWithoutAuditTableIsNotFound(): void
    {
        $this->get('/audit/export?entity='.self::POST)->assertNotFound();
    }

    #[DefineEnvironment('restrictThePostsToAuditors')]
    public function testTheRolesOfTheModelsApply(): void
    {
        Post::create(['title' => 'Secret']);
        RootedNote::create(['body' => 'Public']);
        $user = new User(['email' => 'jane@example.com']);
        $user->id = 42;
        $this->actingAs($user);

        // named: refused, even when the model would not be found otherwise
        $this->get('/audit/export?entity='.self::POST)->assertForbidden();
        // all the models: the posts are left out
        $this->assertSame([[RootedNote::class, 'insert']], $this->entitiesAndTypes($this->ndjson($this->get('/audit/export'))));

        Gate::define('auditor', static fn (): bool => true);
        $this->get('/audit/export?entity='.self::POST)->assertOk();
    }

    #[DefineEnvironment('restrictTheDisabledPosts')]
    public function testTheRoleIsCheckedBeforeTheModelIsLookedUp(): void
    {
        $user = new User(['email' => 'jane@example.com']);
        $user->id = 42;
        $this->actingAs($user);

        // the posts have no audit table: not found, but only to the users who may view them
        $this->get('/audit/export?entity='.self::POST)->assertForbidden();

        Gate::define('auditor', static fn (): bool => true);
        $this->get('/audit/export?entity='.self::POST)->assertNotFound();
    }

    #[DefineEnvironment('scopeTheReadsToAlice')]
    public function testTheReadScopeApplies(): void
    {
        $this->as(7, 'alice', static fn (): Post => Post::create(['title' => 'First']));
        $this->as(8, 'bob', static fn (): Post => Post::create(['title' => 'Second']));

        $rows = $this->ndjson($this->get('/audit/export'));
        $this->assertSame(['7'], \array_map(static fn (array $row): string => (string) $row['blame_id'], $rows));
    }

    #[DefineEnvironment('refuseThePostsInTheReadScope')]
    public function testAModelTheReadScopeRefusesIsRefusedBeforeTheDownload(): void
    {
        RootedNote::create(['body' => 'Public']);

        $this->get('/audit/export?entity='.self::POST)->assertForbidden();
        // without model, it is left out, as the exporter leaves it out
        $this->assertSame([[RootedNote::class, 'insert']], $this->entitiesAndTypes($this->ndjson($this->get('/audit/export'))));
    }

    #[DefineEnvironment('breakTheReadScope')]
    public function testAnErrorOfTheReadScopeFailsBeforeTheDownload(): void
    {
        $this->withoutExceptionHandling();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Broken read scope.');

        $this->get('/audit/export?format=json');
    }

    public function testTheViewAuditGateGuardsTheExport(): void
    {
        Gate::define(AuthorizeViewer::ABILITY, static fn (?User $user): bool => false);

        $this->get('/audit/export')->assertForbidden();
    }

    public function testNothingIsExportedWhileAuditorIsDisabled(): void
    {
        $this->app->make(Auditor::class)->getConfiguration()->disable();

        $this->get('/audit/export')->assertNotFound();
        $this->get('/audit')->assertNotFound();
        $this->get('/audit/'.self::POST)->assertNotFound();
    }

    protected function enableTheViewer(Application $app): void
    {
        // the "web" group encrypts the cookies of the session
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

    protected function restrictTheDisabledPosts(Application $app): void
    {
        $app['config']->set('auditor.skip_disabled_entities', true);
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => false, 'roles' => ['view' => ['auditor']]], RootedNote::class => []]);
    }

    protected function scopeTheReadsToAlice(Application $app): void
    {
        $app['config']->set('auditor.read_scope', static function (Query $query): void {
            $query->addFilter(new SimpleFilter(Query::USER_ID, ['7']));
        });
    }

    protected function refuseThePostsInTheReadScope(Application $app): void
    {
        $app['config']->set('auditor.read_scope', static function (Query $query, string $entity): void {
            if (Post::class === $entity) {
                throw new AccessDeniedException('Not your posts.');
            }
        });
    }

    protected function breakTheReadScope(Application $app): void
    {
        $app['config']->set('auditor.read_scope', static function (): never {
            throw new \RuntimeException('Broken read scope.');
        });
    }

    protected function useAFarTimezone(Application $app): void
    {
        $app['config']->set('auditor.timezone', 'Pacific/Kiritimati');
    }

    /**
     * @param TestResponse<Response> $response
     *
     * @return list<array<string, mixed>>
     */
    private function ndjson(TestResponse $response): array
    {
        $response->assertOk();
        $rows = [];
        foreach (explode("\n", (string) $response->streamedContent()) as $line) {
            if ('' !== $line) {
                $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                \assert(\is_array($row));

                /** @var array<string, mixed> $row */
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * The model (told by the fields of its diffs: posts have a title, notes a body) and the type of each row.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array{?string, mixed}>
     */
    private function entitiesAndTypes(array $rows): array
    {
        return \array_map(static function (array $row): array {
            $diffs = \is_array($row['diffs'] ?? null) ? $row['diffs'] : [];

            return [match (true) {
                \array_key_exists('title', $diffs) => Post::class,
                \array_key_exists('body', $diffs) => RootedNote::class,
                default => null,
            }, $row['type']];
        }, $rows);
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
