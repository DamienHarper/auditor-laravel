<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Console;

use DH\AuditorLaravel\Console\CleanAuditLogsCommand;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\SharedPost;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * @internal
 */
#[CoversClass(CleanAuditLogsCommand::class)]
#[DefineEnvironment('auditPostsAndUsers')]
final class CleanAuditLogsCommandTest extends TestCase
{
    /**
     * Now in the auditor timezone (UTC+14, while PHP's default timezone is UTC).
     */
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        DB::connection('testing')->getSchemaBuilder()->create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password')->nullable();
            $table->timestamps();
        });
        $this->artisan('audit:schema:update')->assertExitCode(0);
        $this->now = new \DateTimeImmutable('now', new \DateTimeZone('Pacific/Kiritimati'));
    }

    protected function tearDown(): void
    {
        $schema = DB::connection('testing')->getSchemaBuilder();
        $schema->dropIfExists('posts_audit');
        $schema->dropIfExists('users_audit');
        $schema->dropIfExists('users');
        $this->dropPostTable();
        parent::tearDown();
    }

    #[DefineEnvironment('auditNothing')]
    public function testCommandWarnsWhenNoEntitiesConfigured(): void
    {
        $this->artisan('audit:clean')
            ->expectsOutput('No entities configured. Nothing to clean.')
            ->assertExitCode(0)
        ;
    }

    public function testTheCutoffIsInTheAuditorTimezone(): void
    {
        $expired = $this->auditedPost('Expired', '-26 hours');
        $kept = $this->auditedPost('Kept', '-22 hours');

        $this->artisan('audit:clean', ['keep' => 'P1D'])->assertExitCode(0);

        $this->assertSame([$kept], $this->postEntries());
        $this->assertNotContains($expired, $this->postEntries());
    }

    public function testTheEntriesOfTheLastTwelveMonthsAreKeptByDefault(): void
    {
        $this->auditedPost('Expired', '-13 months');
        $kept = $this->auditedPost('Kept', '-11 months');

        $this->artisan('audit:clean')
            ->expectsOutputToContain('Cleaning 2 audit tables: entries created before '.$this->now->modify('-12 months')->format('Y-m-d'))
            ->expectsOutputToContain('Audit entries cleaned.')
            ->assertExitCode(0)
        ;

        $this->assertSame([$kept], $this->postEntries());
    }

    public function testTheDateIsPrintedInTheAuditorTimezone(): void
    {
        $date = $this->now->modify('-48 hours');

        $this->artisan('audit:clean', ['--date' => $date->setTimezone(new \DateTimeZone('+05:00'))->format(DATE_ATOM), '--dry-run' => true])
            ->expectsOutputToContain('entries created before '.$date->format('Y-m-d H:i:s'))
            ->assertExitCode(0)
        ;
    }

    public function testADateReplacesTheDuration(): void
    {
        $this->auditedPost('Expired', '-50 hours');
        $kept = $this->auditedPost('Kept', '-46 hours');

        // read in the auditor timezone: in UTC, the cutoff would be 14 hours later
        $this->artisan('audit:clean', ['--date' => $this->now->modify('-48 hours')->format('Y-m-d H:i:s')])->assertExitCode(0);

        $this->assertSame([$kept], $this->postEntries());
    }

    #[TestWith(['P0D'])]
    #[TestWith(['12 months'])]
    public function testAnInvalidDurationIsRefused(string $keep): void
    {
        $this->auditedPost('Old', '-2 years');

        $this->artisan('audit:clean', ['keep' => $keep])
            ->expectsOutput(\sprintf('The "keep" argument must be an ISO 8601 duration greater than zero, such as P12M or P7D; "%s" given.', $keep))
            ->assertExitCode(1)
        ;

        $this->assertCount(1, $this->postEntries());
    }

    public function testAnInvalidDateIsRefused(): void
    {
        $this->artisan('audit:clean', ['--date' => 'someday'])
            ->expectsOutput('Invalid date: "someday".')
            ->assertExitCode(1)
        ;
    }

    #[TestWith(['now'])]
    #[TestWith(['tomorrow'])]
    #[TestWith(['2999-01-01'])]
    public function testADateThatIsNotInThePastIsRefused(string $date): void
    {
        $post = $this->auditedPost('Recent', '-1 hour');

        $this->artisan('audit:clean', ['--date' => $date, '--force' => true])
            ->expectsOutputToContain(\sprintf('The --date must be in the past: "%s" is ', $date))
            ->assertExitCode(1)
        ;

        $this->assertSame([$post], $this->postEntries());
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[TestWith([['keep' => 'P1D']])]
    #[TestWith([['--date' => '2000-01-01']])]
    public function testPoliciesCannotBeCombinedWithACutoff(array $arguments): void
    {
        $post = $this->auditedPost('Old', '-30 years');

        $this->artisan('audit:clean', ['--policies' => true, '--force' => true] + $arguments)
            ->expectsOutput('--policies applies the retention policies of the models only: it cannot be combined with a "keep" duration nor --date.')
            ->assertExitCode(1)
        ;

        $this->assertSame([$post], $this->postEntries());
    }

    #[TestWith(['--include'])]
    #[TestWith(['--exclude'])]
    public function testAnUnknownModelIsRefused(string $option): void
    {
        $this->artisan('audit:clean', [$option => ['App\Models\NonExistent']])
            ->expectsOutput('Entity "App\Models\NonExistent" is not configured for auditing.')
            ->assertExitCode(1)
        ;
    }

    public function testIncludeAndExcludeSelectTheModels(): void
    {
        $post = $this->auditedPost('Old post', '-2 years');
        $user = $this->auditedUser('-2 years');

        $this->artisan('audit:clean', ['--include' => ['\\'.Post::class]])->assertExitCode(0);
        $this->assertSame([], $this->postEntries());
        $this->assertSame([$user], $this->userEntries());

        $this->artisan('audit:clean', ['--exclude' => [User::class]])->assertExitCode(0);
        $this->assertSame([$user], $this->userEntries());

        $this->artisan('audit:clean', ['--exclude' => [User::class, Post::class]])
            ->expectsOutput('Every model is excluded (--exclude). Nothing to clean.')
            ->assertExitCode(0)
        ;
        $this->assertNotContains($post, $this->postEntries());
    }

    #[DefineEnvironment('keepPostsTwoDays')]
    public function testTheMaxAgeOfAModelReplacesTheCutoff(): void
    {
        $this->auditedPost('Expired', '-3 days');
        $kept = $this->auditedPost('Kept', '-1 day');
        $user = $this->auditedUser('-3 days');

        $this->artisan('audit:clean')
            ->expectsTable(['Model', 'Max age', 'Max entries'], [[Post::class, 'P2D', '-']])
            ->expectsOutputToContain('posts_audit ('.Post::class.')')
            ->assertExitCode(0)
        ;

        $this->assertSame([$kept], $this->postEntries());
        $this->assertSame([$user], $this->userEntries());
    }

    #[DefineEnvironment('keepTwoPosts')]
    public function testOnlyTheMaxEntriesMostRecentEntriesAreKept(): void
    {
        $this->auditedPost('First', '-3 hours');
        $second = $this->auditedPost('Second', '-2 hours');
        $third = $this->auditedPost('Third', '-1 hour');

        $this->artisan('audit:clean')->assertExitCode(0);

        $this->assertSame([$second, $third], $this->postEntries());
    }

    #[DefineEnvironment('keepTwoPosts')]
    public function testOnlyThePoliciesApplyWithPolicies(): void
    {
        $this->auditedPost('First', '-3 years');
        $second = $this->auditedPost('Second', '-2 years');
        $third = $this->auditedPost('Third', '-1 hour');
        $user = $this->auditedUser('-3 years');

        $this->artisan('audit:clean', ['--policies' => true])
            ->expectsOutputToContain('Cleaning 1 audit table: entries created before their own cutoff, or by their retention policy.')
            ->assertExitCode(0)
        ;

        $this->assertSame([$second, $third], $this->postEntries());
        $this->assertSame([$user], $this->userEntries());
    }

    #[DefineEnvironment('keepTwoPostsSharedWithSharedPost')]
    public function testModelsThatShareAnAuditTableShareItsPolicy(): void
    {
        $this->auditedPost('First', '-3 years');
        $second = $this->auditedPost('Second', '-2 years');
        $third = (string) SharedPost::create(['title' => 'Third'])->id;

        // SharedPost has no policy of its own: its entries are cleaned with the policy of Post
        $this->artisan('audit:clean', ['--policies' => true])
            ->expectsTable(['Model', 'Max age', 'Max entries'], [[Post::class, '-', 2]])
            ->expectsOutputToContain('Cleaning 1 audit table')
            ->expectsOutputToContain(\sprintf('posts_audit (%s, %s)', Post::class, SharedPost::class))
            ->assertExitCode(0)
        ;

        $this->assertSame([$second, $third], $this->postEntries());
    }

    /**
     * @param array<string, mixed> $selection
     */
    #[DefineEnvironment('keepTwoPostsSharedWithSharedPost')]
    #[TestWith([['--include' => [SharedPost::class]]])]
    #[TestWith([['--exclude' => [Post::class]]])]
    public function testASelectionCannotSplitTheModelsOfAnAuditTable(array $selection): void
    {
        $post = $this->auditedPost('Old', '-30 years');

        $this->artisan('audit:clean', ['--force' => true] + $selection)
            ->expectsOutput(\sprintf('Models %s, %s share the audit table "posts_audit", which is cleaned as a whole: select all of them or none (--include, --exclude).', Post::class, SharedPost::class))
            ->assertExitCode(1)
        ;

        $this->assertSame([$post], $this->postEntries());
    }

    #[DefineEnvironment('keepPostsAndSharedPostsDifferently')]
    public function testModelsThatShareAnAuditTableCannotHaveDifferentPolicies(): void
    {
        $post = $this->auditedPost('Old', '-3 years');
        $user = $this->auditedUser('-3 years');

        // only the tables cleaned are checked
        $this->artisan('audit:clean', ['--include' => [User::class], '--force' => true])
            ->assertExitCode(0)
        ;
        $this->assertNotContains($user, $this->userEntries());

        $this->artisan('audit:clean', ['--force' => true])
            ->expectsOutput(\sprintf('Models %s, %s share the audit table "posts_audit" but have different retention policies: give them the same one.', Post::class, SharedPost::class))
            ->assertExitCode(1)
        ;

        $this->assertSame([$post], $this->postEntries());
    }

    #[DefineEnvironment('keepPostsAndSharedPostsAYear')]
    public function testPoliciesSpelledDifferentlyAreTheSame(): void
    {
        $this->auditedPost('Old', '-2 years');
        $post = $this->auditedPost('Recent', '-6 months');

        $this->artisan('audit:clean', ['--force' => true])->assertExitCode(0);

        $this->assertSame([$post], $this->postEntries());
    }

    public function testNothingIsCleanedWithPoliciesWithoutPolicy(): void
    {
        $post = $this->auditedPost('Old', '-3 years');

        $this->artisan('audit:clean', ['--policies' => true])
            ->expectsOutput('No model has a retention policy, and retention.default_max_age is not set. Nothing to clean.')
            ->assertExitCode(0)
        ;

        $this->assertSame([$post], $this->postEntries());
    }

    #[DefineEnvironment('keepTwoPostsAndOneYearByDefault')]
    public function testTheDefaultMaxAgeAppliesToTheModelsWithoutMaxAgeWithPolicies(): void
    {
        $this->auditedPost('Old', '-3 years');
        $post = $this->auditedPost('Recent', '-1 hour');
        $this->auditedUser('-2 years');
        $user = $this->auditedUser('-6 months');

        $this->artisan('audit:clean', ['--policies' => true])->assertExitCode(0);

        $this->assertSame([$post], $this->postEntries());
        $this->assertSame([$user], $this->userEntries());
    }

    public function testADryRunDeletesNothing(): void
    {
        $post = $this->auditedPost('Old', '-2 years');

        $this->artisan('audit:clean', ['--dry-run' => true, '--dump-sql' => true])
            ->expectsOutputToContain('Dry run on 2 audit tables')
            ->expectsOutput('SQL statements to run:')
            ->expectsOutputToContain('delete from "posts_audit" where "created_at" <')
            ->expectsOutput('Dry run: nothing was deleted.')
            ->assertExitCode(0)
        ;

        $this->assertSame([$post], $this->postEntries());
    }

    public function testTheStatementsRunArePrintedWithDumpSql(): void
    {
        $this->auditedPost('Old', '-2 years');

        $this->artisan('audit:clean', ['--dump-sql' => true])
            ->expectsOutput('SQL statements run:')
            ->expectsOutputToContain('delete from "users_audit" where "created_at" <')
            ->assertExitCode(0)
        ;

        $this->assertSame([], $this->postEntries());
    }

    public function testTheCommandAsksForConfirmationInProduction(): void
    {
        $post = $this->auditedPost('Old', '-2 years');
        $this->app['env'] = 'production';

        $this->artisan('audit:clean')
            ->expectsOutputToContain('CLEANING 2 AUDIT TABLES')
            ->expectsConfirmation('Are you sure you want to run this command?', 'no')
            ->assertExitCode(1)
        ;
        $this->assertSame([$post], $this->postEntries());

        $this->artisan('audit:clean', ['--force' => true])->assertExitCode(0);
        $this->assertSame([], $this->postEntries());
    }

    public function testAnIsolatedRunDoesNothingWhileAnotherRuns(): void
    {
        $post = $this->auditedPost('Old', '-2 years');
        $lock = Cache::lock('framework'.\DIRECTORY_SEPARATOR.'command-audit:clean', 60);
        $this->assertTrue($lock->get());

        try {
            $this->artisan('audit:clean', ['--isolated' => true])
                ->expectsOutputToContain('already running')
                ->assertExitCode(0)
            ;
        } finally {
            $lock->release();
        }

        $this->assertSame([$post], $this->postEntries());
    }

    protected function auditPostsAndUsers(Application $app): void
    {
        $app['config']->set('app.timezone', 'UTC');
        $app['config']->set('auditor.timezone', 'Pacific/Kiritimati');
        $app['config']->set('auditor.entities', [Post::class => [], User::class => []]);
    }

    protected function auditNothing(Application $app): void
    {
        $app['config']->set('auditor.entities', []);
    }

    protected function keepPostsTwoDays(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['max_age' => 'P2D'], User::class => []]);
    }

    protected function keepTwoPosts(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['max_entries' => 2], User::class => []]);
    }

    protected function keepTwoPostsSharedWithSharedPost(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['max_entries' => 2], SharedPost::class => [], User::class => []]);
    }

    protected function keepPostsAndSharedPostsDifferently(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['max_age' => 'P2D'], SharedPost::class => ['max_age' => 'P1Y'], User::class => []]);
    }

    protected function keepPostsAndSharedPostsAYear(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['max_age' => 'P1Y'], SharedPost::class => ['max_age' => 'P12M'], User::class => []]);
    }

    protected function keepTwoPostsAndOneYearByDefault(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['max_entries' => 1], User::class => []]);
        $app['config']->set('auditor.retention', ['default_max_age' => 'P1Y']);
    }

    /**
     * Creates a post whose insert entry is dated $age ago, and returns its id.
     */
    private function auditedPost(string $title, string $age): string
    {
        $id = (string) Post::create(['title' => $title])->id;
        $this->age('posts_audit', $id, $age);

        return $id;
    }

    private function auditedUser(string $age): string
    {
        $id = (string) User::create(['name' => 'User', 'email' => uniqid('user', true).'@example.com'])->id;
        $this->age('users_audit', $id, $age);

        return $id;
    }

    private function age(string $auditTable, string $id, string $age): void
    {
        DB::connection('testing')->table($auditTable)->where('object_id', $id)->update(['created_at' => $this->now->modify($age)->format('Y-m-d H:i:s')]);
    }

    /**
     * @return list<string>
     */
    private function postEntries(): array
    {
        return $this->objectIds('posts_audit');
    }

    /**
     * @return list<string>
     */
    private function userEntries(): array
    {
        return $this->objectIds('users_audit');
    }

    /**
     * @return list<string>
     */
    private function objectIds(string $auditTable): array
    {
        return DB::connection('testing')->table($auditTable)->orderBy('id')->pluck('object_id')->map(static fn (mixed $id): string => (string) $id)->all();
    }
}
