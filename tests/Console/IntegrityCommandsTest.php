<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Console;

use DH\Auditor\Event\ChainVerifiedEvent;
use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Integrity\VerificationRecord;
use DH\Auditor\Integrity\Violation;
use DH\Auditor\Integrity\ViolationKind;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Integrity\IntegrityManager;
use DH\AuditorLaravel\Console\AdoptAuditLogsCommand;
use DH\AuditorLaravel\Console\CreateCheckpointCommand;
use DH\AuditorLaravel\Console\GenerateIntegrityKeyCommand;
use DH\AuditorLaravel\Console\VerifyAuditLogsCommand;
use DH\AuditorLaravel\Tests\Fixtures\Console\BufferedConsoleOutput;
use DH\AuditorLaravel\Tests\Fixtures\Integrity\FakeTimestampAuthority;
use DH\AuditorLaravel\Tests\Fixtures\Integrity\ThrowingTimestampAuthority;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * audit:verify, audit:checkpoint, audit:integrity:keygen and audit:integrity:adopt on the chained audit table of the posts.
 *
 * @internal
 */
#[DefineEnvironment('chainThePosts')]
#[CoversClass(VerifyAuditLogsCommand::class)]
#[CoversClass(CreateCheckpointCommand::class)]
#[CoversClass(GenerateIntegrityKeyCommand::class)]
#[CoversClass(AdoptAuditLogsCommand::class)]
final class IntegrityCommandsTest extends TestCase
{
    private static ?KeyPair $keyPair = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        $this->artisan('audit:schema:update')->assertExitCode(0);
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

    public function testAnIntactChainIsVerified(): void
    {
        $this->writePosts();

        $this->artisan('audit:verify')
            ->expectsOutputToContain('posts_audit')
            ->expectsOutput('3 chained entries, 0 checkpoints, last entry #3.')
            ->expectsOutput('The chain is intact.')
            ->assertExitCode(0)
        ;
    }

    public function testAModifiedEntryFailsTheVerification(): void
    {
        $this->writePosts();
        DB::connection('testing')->table('posts_audit')->where('id', 2)->update(['blame_id' => 'someone else']);

        $this->artisan('audit:verify', ['models' => [Post::class]])
            ->expectsOutputToContain('modified_entry')
            ->expectsOutput('1 findings.')
            ->assertExitCode(1)
        ;
    }

    public function testTheReportIsWrittenAsJson(): void
    {
        $this->writePosts();

        $this->assertSame(0, Artisan::call('audit:verify', ['--format' => 'json']));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertIsArray($report);
        $this->assertTrue($report['valid']);
        $this->assertSame('posts_audit', $report['tables'][0]['table'] ?? null);
        $this->assertTrue($report['tables'][0]['recorded'] ?? null);
        $this->assertTrue($report['recorded'] ?? null);
    }

    public function testAnUnknownFormatIsRefused(): void
    {
        $this->artisan('audit:verify', ['--format' => 'xml'])
            ->expectsOutputToContain('The format must be "text" or "json", "xml" given.')
            ->assertExitCode(2)
        ;
    }

    public function testAModelThatIsNotAuditedIsRefused(): void
    {
        $this->artisan('audit:verify', ['models' => [\stdClass::class]])->assertExitCode(1);
        $this->artisan('audit:checkpoint', ['models' => [\stdClass::class]])->assertExitCode(1);
    }

    #[DefineEnvironment('chainNothing')]
    public function testNothingIsDoneWithoutChainedTable(): void
    {
        $this->artisan('audit:verify')
            ->expectsOutputToContain('No audit table is chained')
            ->assertExitCode(0)
        ;
        $this->artisan('audit:checkpoint')
            ->expectsOutputToContain('No audit table is chained')
            ->assertExitCode(0)
        ;
    }

    #[DefineEnvironment('chainNothing')]
    public function testTheJsonReportIsAloneOnTheStandardOutput(): void
    {
        $output = new BufferedConsoleOutput();

        $this->assertSame(0, Artisan::call('audit:verify', ['--format' => 'json'], $output));

        $this->assertSame(['valid' => true, 'recorded' => null, 'tables' => []], json_decode($output->fetch(), true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('No audit table is chained', $output->getErrorOutput()->fetch());
    }

    public function testTheErrorsAreWrittenOnTheErrorOutput(): void
    {
        $output = new BufferedConsoleOutput();

        $this->assertSame(2, Artisan::call('audit:verify', ['--format' => 'xml'], $output));
        $this->assertSame(1, Artisan::call('audit:verify', ['models' => [\stdClass::class], '--format' => 'json'], $output));

        $this->assertSame('', $output->fetch());
        $errors = $output->getErrorOutput()->fetch();
        $this->assertStringContainsString('The format must be "text" or "json", "xml" given.', $errors);
        $this->assertStringContainsString('stdClass', $errors);
    }

    public function testEachVerificationIsRecordedSignedAndGivenToTheEvent(): void
    {
        $this->writePosts();
        $records = [];
        Event::listen(static function (ChainVerifiedEvent $event) use (&$records): void {
            $records[] = $event->record;
        });

        $this->artisan('audit:verify', ['--dispatch-events' => true])->assertExitCode(0);

        $manager = new IntegrityManager($this->app->make(EloquentProvider::class));
        $record = $manager->getLastVerification('posts_audit');
        $this->assertInstanceOf(VerificationRecord::class, $record);
        $this->assertTrue($record->valid);
        $this->assertSame(3, $record->entries);
        $this->assertSame(3, $record->lastEntryId);
        $this->assertFalse($record->fromLastSeal);
        $this->assertFalse($record->anchored);
        $this->assertSame(KeyPair::keyId(self::keyPair()->publicKey), $record->keyId);
        $this->assertNotNull($record->signature);
        $this->assertCount(1, $records);
        $this->assertSame($record->id, $records[0]?->id);
        $this->assertSame(1, DB::connection('testing')->table('audit_verification')->count());

        // a failed verification is recorded too, with its violations
        DB::connection('testing')->table('posts_audit')->where('id', 2)->update(['blame_id' => 'someone else']);
        $this->artisan('audit:verify', ['--from-last-seal' => true])->assertExitCode(1);
        $record = $manager->getLastVerification('posts_audit');
        $this->assertInstanceOf(VerificationRecord::class, $record);
        $this->assertFalse($record->valid);
        // no seal to start from
        $this->assertFalse($record->fromLastSeal);
        $this->assertSame([ViolationKind::ModifiedEntry->value => 1], $record->violations);
    }

    public function testNothingIsRecordedWithNoRecord(): void
    {
        $this->writePosts();
        $records = [];
        Event::listen(static function (ChainVerifiedEvent $event) use (&$records): void {
            $records[] = $event->record;
        });

        $this->artisan('audit:verify', ['--no-record' => true, '--dispatch-events' => true])->assertExitCode(0);

        $this->assertSame(0, DB::connection('testing')->table('audit_verification')->count());
        $this->assertSame([null], $records);
    }

    public function testARecordThatCannotBeStoredFailsTheCommand(): void
    {
        $this->writePosts();
        // the audit tables of a new version not updated yet
        DB::connection('testing')->getSchemaBuilder()->drop('audit_verification');

        $output = new BufferedConsoleOutput();
        $this->assertSame(1, Artisan::call('audit:verify', [], $output));
        $this->assertStringContainsString('The chain is intact.', $output->fetch());
        $this->assertStringContainsString('The verification of "posts_audit" could not be recorded (--no-record verifies without storing it):', self::flat($output->getErrorOutput()->fetch()));

        $output = new BufferedConsoleOutput();
        $this->assertSame(1, Artisan::call('audit:verify', ['--format' => 'json'], $output));
        $report = json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($report);
        $this->assertTrue($report['valid']);
        $this->assertSame([false], array_column($report['tables'], 'recorded'), 'what failed is told');
        $this->assertFalse($report['recorded'] ?? null);

        $output = new BufferedConsoleOutput();
        $this->assertSame(0, Artisan::call('audit:verify', ['--no-record' => true, '--format' => 'json'], $output));
        $report = json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($report);
        $this->assertSame([null], array_column($report['tables'], 'recorded'), 'nothing to record');
        $this->assertArrayHasKey('recorded', $report);
        $this->assertNull($report['recorded']);
    }

    #[DefineEnvironment('verifyKeysOnly')]
    public function testWithTheVerifyKeysOnlyAVerificationIsNotRecorded(): void
    {
        $this->writePosts();

        $output = new BufferedConsoleOutput();
        $this->assertSame(1, Artisan::call('audit:verify', [], $output));
        $this->assertStringContainsString('The chain is intact.', $output->fetch());
        $this->assertStringContainsString('requires the integrity signing key when verify keys are configured', self::flat($output->getErrorOutput()->fetch()));
        $this->assertSame(0, DB::connection('testing')->table('audit_verification')->count());

        $this->assertSame(0, Artisan::call('audit:verify', ['--no-record' => true], new BufferedConsoleOutput()));
    }

    public function testTheLastEntryIsSealedOnce(): void
    {
        $this->writePosts();
        $checkpoints = [];
        Event::listen(static function (CheckpointCreatedEvent $event) use (&$checkpoints): void {
            $checkpoints[] = $event->checkpoint;
        });

        $this->artisan('audit:checkpoint')
            ->expectsTable(['Audit table', 'Checkpoint', 'Sealed entry', 'Key', 'Timestamps added'], [['posts_audit', 1, 3, KeyPair::keyId(self::keyPair()->publicKey), 0]])
            ->assertExitCode(0)
        ;
        $this->artisan('audit:checkpoint')
            ->expectsTable(['Audit table', 'Checkpoint', 'Sealed entry', 'Key', 'Timestamps added'], [['posts_audit', 'already sealed', '-', '-', 0]])
            ->assertExitCode(0)
        ;

        $this->assertCount(1, $checkpoints, 'The checkpoint is dispatched on the Laravel events.');
        $this->assertSame(CheckpointKind::Seal, $checkpoints[0]->kind);
        $this->artisan('audit:verify', ['--from-last-seal' => true])
            ->expectsOutput('0 chained entries, 1 checkpoints.')
            ->expectsOutput('The chain is intact.')
            ->assertExitCode(0)
        ;
    }

    #[DefineEnvironment('chainThePostsAndTheUsers')]
    public function testATableThatCannotBeSealedDoesNotStopTheOthers(): void
    {
        $this->createUserTable();
        $this->writePosts();
        User::create(['email' => 'dana@example.com']);
        Event::listen(static function (CheckpointCreatedEvent $event): void {
            if ('posts_audit' === $event->checkpoint->auditTable) {
                throw new \RuntimeException('Unreachable storage.');
            }
        });

        $keyId = KeyPair::keyId(self::keyPair()->publicKey);
        $this->artisan('audit:checkpoint')
            ->expectsOutputToContain('The seal checkpoint #1 of the audit table "posts_audit" is stored')
            ->expectsTable(['Audit table', 'Checkpoint', 'Sealed entry', 'Key', 'Timestamps added'], [['posts_audit', 1, 3, $keyId, 0], ['users_audit', 2, 1, $keyId, 0]])
            ->assertExitCode(1)
        ;
    }

    #[DefineEnvironment('chainThePostsAndTheUsers')]
    public function testATableThatFailsToBeSealedIsReported(): void
    {
        $this->createUserTable();
        $this->writePosts();
        User::create(['email' => 'dana@example.com']);
        // a hash that no checkpoint can hold
        DB::connection('testing')->table('posts_audit')->update(['hash' => 'not a hash']);

        $this->artisan('audit:checkpoint')
            ->expectsOutputToContain('The audit table "posts_audit" could not be sealed:')
            ->expectsTable(['Audit table', 'Checkpoint', 'Sealed entry', 'Key', 'Timestamps added'], [['posts_audit', 'not sealed', '-', '-', 0], ['users_audit', 1, 1, KeyPair::keyId(self::keyPair()->publicKey), 0]])
            ->assertExitCode(1)
        ;
        $this->assertSame(0, DB::connection('testing')->table('audit_checkpoint')->where('audit_table', 'posts_audit')->count());
    }

    #[DefineEnvironment('chainThePostsAndTheUsers')]
    public function testATableThatCannotBeVerifiedDoesNotStopTheOthers(): void
    {
        $this->createUserTable();
        User::create(['email' => 'dana@example.com']);
        // the audit table of the posts, verified first, is gone
        DB::connection('testing')->getSchemaBuilder()->drop('posts_audit');
        $error = 'The audit table "posts_audit" could not be verified:';

        $output = new BufferedConsoleOutput();
        $this->assertSame(1, Artisan::call('audit:verify', [], $output));
        $this->assertStringContainsString($error, self::flat($output->getErrorOutput()->fetch()));
        $this->assertStringContainsString('users_audit', $display = $output->fetch(), 'The other tables are verified.');
        $this->assertStringContainsString('The chain is intact.', $display);

        $output = new BufferedConsoleOutput();
        $this->assertSame(1, Artisan::call('audit:verify', ['--format' => 'json'], $output));
        $this->assertStringContainsString($error, self::flat($output->getErrorOutput()->fetch()));
        $report = json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($report);
        $this->assertFalse($report['valid']);
        // reported as unverifiable, so that a monitoring reading the report alerts
        $this->assertSame(['posts_audit', 'users_audit'], array_column($report['tables'], 'table'));
        $this->assertFalse($report['tables'][0]['valid']);
        $this->assertSame(ViolationKind::Unverifiable->value, $report['tables'][0]['violations'][0]['kind']);
        $this->assertStringStartsWith('The table could not be verified: ', $report['tables'][0]['violations'][0]['message']);
        $this->assertTrue($report['tables'][1]['valid']);

        // and in the event, so that the listeners that alert on a violation alert on it
        $reports = [];
        Event::listen(static function (ChainVerifiedEvent $event) use (&$reports): void {
            $reports[$event->report->auditTable] = $event->report->isValid();
        });
        $this->assertSame(1, Artisan::call('audit:verify', ['--dispatch-events' => true], new BufferedConsoleOutput()));
        $this->assertSame(['posts_audit' => false, 'users_audit' => true], $reports);

        // compared with the anchored copy: the table that could not be verified was not
        $anchor = (string) tempnam(sys_get_temp_dir(), 'dh_auditor_anchor_');

        try {
            $this->assertSame(1, Artisan::call('audit:verify', ['--anchor' => $anchor], new BufferedConsoleOutput()));
        } finally {
            unlink($anchor);
        }

        $manager = new IntegrityManager($this->app->make(EloquentProvider::class));
        $this->assertFalse($manager->getLastVerification('posts_audit')?->anchored);
        $this->assertTrue($manager->getLastVerification('users_audit')?->anchored);
    }

    #[DefineEnvironment('chainThePostsAndTheUsers')]
    public function testAListenerThatFailsDoesNotStopTheVerificationOfTheOthers(): void
    {
        $this->createUserTable();
        $this->writePosts();
        User::create(['email' => 'dana@example.com']);
        $reports = [];
        Event::listen(static function (ChainVerifiedEvent $event) use (&$reports): never {
            $reports[] = $event->report->auditTable;

            // an alert that cannot be sent
            throw new \RuntimeException('Unreachable alerting.');
        });

        $output = new BufferedConsoleOutput();
        $this->assertSame(1, Artisan::call('audit:verify', ['--dispatch-events' => true], $output));
        $this->assertSame(['posts_audit', 'users_audit'], $reports);
        $errors = self::flat($output->getErrorOutput()->fetch());
        $this->assertStringContainsString('A listener of ChainVerifiedEvent failed for the audit table "posts_audit": Unreachable alerting.', $errors);
        $this->assertStringContainsString('A listener of ChainVerifiedEvent failed for the audit table "users_audit": Unreachable alerting.', $errors);

        // the JSON report says the chains are valid, the command still fails
        $output = new BufferedConsoleOutput();
        $this->assertSame(1, Artisan::call('audit:verify', ['--dispatch-events' => true, '--format' => 'json'], $output));
        $report = json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($report);
        $this->assertTrue($report['valid']);
    }

    #[DefineEnvironment('chainThePostsAndTheUsers')]
    public function testATableBeingAdoptedIsNotCleanedAndDoesNotStopTheOthers(): void
    {
        $this->createUserTable();
        // an old entry of the users, before their chain
        DB::connection('testing')->table('users_audit')->insert(['schema_version' => 2, 'type' => 'insert', 'object_id' => 'old', 'diffs' => '{}', 'created_at' => '2020-01-01 00:00:00']);
        User::create(['email' => 'dana@example.com']);
        $this->writePosts();
        DB::connection('testing')->table('posts_audit')->update(['created_at' => '2020-01-01 00:00:00']);
        DB::connection('testing')->table('audit_chain')->where('audit_table', 'posts_audit')->update(['adoption' => 1]);
        $refusal = 'The audit entries of posts_audit ('.Post::class.') could not be cleaned: An adoption of the old entries of "posts_audit" is in progress';

        // the dry run says it too
        $output = new BufferedConsoleOutput();
        $this->assertSame(1, Artisan::call('audit:clean', ['keep' => 'P1D', '--force' => true, '--dry-run' => true], $output));
        $this->assertStringContainsString($refusal, self::flat($output->fetch()));

        $output = new BufferedConsoleOutput();
        $this->assertSame(1, Artisan::call('audit:clean', ['keep' => 'P1D', '--force' => true], $output));
        $display = self::flat($output->fetch());
        $this->assertStringContainsString($refusal, $display);
        $this->assertStringContainsString('✗ posts_audit', $display);
        $this->assertStringNotContainsString('✓ posts_audit', $display);
        $this->assertStringContainsString('✓ users_audit', $display);
        $this->assertStringNotContainsString('Audit entries cleaned.', $display);
        $this->assertSame(1, DB::connection('testing')->table('users_audit')->count(), 'The other tables are cleaned.');
        $this->assertSame(3, DB::connection('testing')->table('posts_audit')->count());
    }

    public function testATableWhosePruneCheckpointIsNotPublishedIsCleaned(): void
    {
        $this->writePosts();
        DB::connection('testing')->table('posts_audit')->update(['created_at' => '2020-01-01 00:00:00']);
        Event::listen(CheckpointCreatedEvent::class, static function (): never {
            throw new \RuntimeException('Unreachable storage.');
        });

        $output = new BufferedConsoleOutput();
        $this->assertSame(1, Artisan::call('audit:clean', ['keep' => 'P1D', '--force' => true, '--dump-sql' => true], $output));
        $display = self::flat($output->fetch());
        $this->assertStringContainsString('The audit entries of posts_audit ('.Post::class.') were cleaned, but their prune checkpoint was not published: The prune checkpoint #', $display);
        $this->assertStringContainsString('Unreachable storage.', $display);
        $this->assertStringContainsString('✓ posts_audit', $display);
        $this->assertStringContainsString('delete from "posts_audit"', $display, 'The statements run are listed.');
        $this->assertStringNotContainsString('Audit entries cleaned.', $display);
        $this->assertSame(0, DB::connection('testing')->table('posts_audit')->count());
        $this->assertSame(1, DB::connection('testing')->table('audit_checkpoint')->count(), 'The prune checkpoint is stored.');
    }

    public function testAdoptChainsTheOldEntries(): void
    {
        foreach (['PT2M', 'PT1M'] as $age) {
            DB::connection('testing')->table('posts_audit')->insert([
                'schema_version' => 2,
                'type' => 'update',
                'object_id' => 'old',
                'diffs' => '{}',
                'created_at' => new \DateTimeImmutable()->sub(new \DateInterval($age))->format('Y-m-d H:i:s'),
            ]);
        }

        $this->writePosts();
        $this->artisan('audit:verify')->expectsOutputToContain('written before')->assertExitCode(0);

        $this->artisan('audit:integrity:adopt', ['--dry-run' => true])
            ->expectsTable(['Audit table', 'Old entries to chain', 'Entries to link again', 'Seal'], [['posts_audit', 2, 3, '-']])
            ->assertExitCode(0)
        ;
        $this->artisan('audit:integrity:adopt', ['--seal' => true])
            ->expectsTable(['Audit table', 'Old entries chained', 'Entries linked again', 'Seal'], [['posts_audit', 2, 3, '#1']])
            ->expectsOutput('Adopted: run audit:verify to check the tables.')
            ->assertExitCode(0)
        ;
        $this->artisan('audit:verify')
            ->expectsOutput('5 chained entries, 1 checkpoints, last entry #5.')
            ->expectsOutput('The chain is intact.')
            ->assertExitCode(0)
        ;
        // refused once a table has a checkpoint (on the error output)
        $output = new BufferedConsoleOutput();
        $this->assertSame(1, Artisan::call('audit:integrity:adopt', [], $output));
        $errors = self::flat($output->getErrorOutput()->fetch());
        $this->assertStringContainsString('has checkpoints', $errors);
        $this->assertStringNotContainsString('in progress', $errors, 'No adoption started.');
        $this->artisan('audit:integrity:adopt', ['--batch-size' => '0'])->assertExitCode(2);
    }

    public function testAdoptWithoutSealSaysToSeal(): void
    {
        $this->writePosts();

        $this->artisan('audit:integrity:adopt')
            ->expectsTable(['Audit table', 'Old entries chained', 'Entries linked again', 'Seal'], [['posts_audit', 0, 0, '-']])
            ->expectsOutput('Adopted: seal the tables (audit:checkpoint) to fix this state, then run audit:verify.')
            ->assertExitCode(0)
        ;
    }

    #[DefineEnvironment('timestampAndAnchor')]
    public function testTheCheckpointsAreTimestampedAndAnchored(): void
    {
        $this->writePosts();
        $keyId = KeyPair::keyId(self::keyPair()->publicKey);
        touch(self::anchorPath());

        try {
            $this->artisan('audit:checkpoint')
                ->expectsTable(['Audit table', 'Checkpoint', 'Sealed entry', 'Key', 'Timestamps added'], [['posts_audit', 1, 3, $keyId, 1]])
                ->assertExitCode(0)
            ;
            $this->assertTrue(new IntegrityManager($this->app->make(EloquentProvider::class))->getCheckpoints('posts_audit')[0]->isTimestampedBy('fake'));

            $reports = [];
            Event::listen(static function (ChainVerifiedEvent $event) use (&$reports): void {
                $reports[] = $event->report;
            });
            $this->artisan('audit:verify', ['--anchor' => self::anchorPath(), '--dispatch-events' => true])
                ->expectsOutput('3 chained entries, 1 checkpoints, 1 found in the anchored copy, last entry #3.')
                ->assertExitCode(0)
            ;
            $this->assertCount(1, $reports);
            $this->assertSame(1, $reports[0]->anchoredCheckpoints);
            $this->assertTrue(new IntegrityManager($this->app->make(EloquentProvider::class))->getLastVerification('posts_audit')?->anchored, 'recorded as compared with the anchored copy');

            DB::connection('testing')->table('audit_checkpoint')->delete();
            $this->artisan('audit:verify', ['--anchor' => self::anchorPath()])
                ->expectsOutputToContain('missing from the database')
                ->assertExitCode(1)
            ;
            $this->assertCount(1, $reports, 'No event without --dispatch-events.');

            // a copy not created yet: nothing to compare for a table without checkpoint
            $this->artisan('audit:verify', ['--anchor' => self::anchorPath().'.missing'])->assertExitCode(0);
            $this->artisan('audit:checkpoint')->assertExitCode(0);
            $this->artisan('audit:verify', ['--anchor' => self::anchorPath().'.missing', '--dispatch-events' => true])
                ->expectsOutput('3 chained entries, 1 checkpoints, last entry #3.')
                ->expectsOutputToContain('anchor_unavailable')
                ->assertExitCode(1)
            ;
            $this->assertSame([\sprintf('The anchored copy "%s.missing" does not exist, although the table has checkpoints: they were never published, or the copy was deleted.', self::anchorPath())], \array_map(static fn (Violation $violation): string => $violation->message, $reports[1]->getViolations()), 'The report of the event says it.');
            $this->assertSame(1, Artisan::call('audit:verify', ['--anchor' => self::anchorPath().'.missing', '--format' => 'json']));
            $json = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($json);
            $this->assertFalse($json['valid']);
            $this->assertSame(['anchor_unavailable'], array_column($json['tables'][0]['violations'], 'kind'));

            // a copy that cannot be read: the tables are verified without it
            file_put_contents(self::anchorPath().'.broken', "not json\n");
            $this->artisan('audit:verify', ['--anchor' => self::anchorPath().'.broken', '--dispatch-events' => true])
                ->expectsOutputToContain('is not JSON')
                ->expectsOutput('3 chained entries, 1 checkpoints, last entry #3.')
                ->expectsOutputToContain('anchor_unavailable')
                ->assertExitCode(1)
            ;
            $this->assertSame([\sprintf('The anchored copy "%s.broken" cannot be read: the table was verified without it.', self::anchorPath())], \array_map(static fn (Violation $violation): string => $violation->message, $reports[2]->getViolations()));

            // a copy that holds the checkpoints
            file_put_contents(self::anchorPath().'.broken', '');
            foreach (new IntegrityManager($this->app->make(EloquentProvider::class))->getCheckpoints('posts_audit') as $checkpoint) {
                new NdjsonCheckpointLog(self::anchorPath().'.broken')->publish($checkpoint);
            }

            $this->artisan('audit:verify', ['--anchor' => self::anchorPath().'.broken'])
                ->expectsOutput('The chain is intact.')
                ->assertExitCode(0)
            ;
        } finally {
            @unlink(self::anchorPath());
            @unlink(self::anchorPath().'.broken');
        }
    }

    public function testAnAdoptionThatCannotBeCheckedDoesNotStopTheCommand(): void
    {
        DB::connection('testing')->table('posts_audit')->insert(['schema_version' => 2, 'type' => 'update', 'object_id' => 'old', 'diffs' => '{}', 'created_at' => new \DateTimeImmutable()->sub(new \DateInterval('PT1M'))->format('Y-m-d H:i:s')]);
        $this->writePosts();
        DB::connection('testing')->statement('DROP TABLE audit_chain');

        $output = new BufferedConsoleOutput();
        $this->assertSame(1, Artisan::call('audit:integrity:adopt', [], $output));
        $this->assertStringContainsString('The adoption of "posts_audit" may be in progress (it could not be checked): no checkpoint can be written until it is finished.', self::flat($output->getErrorOutput()->fetch()));
    }

    #[DefineEnvironment('timestampAndAnchor')]
    public function testTheCheckpointsMissingFromTheAnchoredCopyAreAppendedToIt(): void
    {
        $this->writePosts();

        try {
            // the copy not created yet: the publication fails, and the file is not created
            $output = new BufferedConsoleOutput();
            $this->assertSame(1, Artisan::call('audit:checkpoint', [], $output));
            $this->assertStringContainsString(\sprintf('The checkpoint log "%s" does not exist: create it empty once', self::anchorPath()), self::flat($output->getErrorOutput()->fetch()));
            $this->assertFileDoesNotExist(self::anchorPath());
            touch(self::anchorPath());

            $this->artisan('audit:checkpoint')
                ->expectsOutputToContain('1 checkpoint(s) of "posts_audit"')
                ->assertExitCode(0)
            ;
            $this->assertSame([1], \array_map(static fn (Checkpoint $checkpoint): ?int => $checkpoint->id, new NdjsonCheckpointLog(self::anchorPath())->read()));
            $this->artisan('audit:checkpoint')
                ->doesntExpectOutputToContain('checkpoint(s) of')
                ->assertExitCode(0)
            ;

            // a copy that does not exist is not written again from the database, nor does it fail the run (a table
            // sealed before the copy was configured)
            unlink(self::anchorPath());
            $output = new BufferedConsoleOutput();
            $this->assertSame(0, Artisan::call('audit:checkpoint', [], $output));
            $errors = self::flat($output->getErrorOutput()->fetch());
            $this->assertStringContainsString('The anchored copy does not exist, although "posts_audit" has checkpoints: create it empty to append them, unless it was deleted.', $errors);
            $this->assertStringNotContainsString('could not be appended', $errors);
            $this->assertFileDoesNotExist(self::anchorPath());

            // a copy that cannot be read fails the run
            file_put_contents(self::anchorPath(), "not json\n");
            $this->artisan('audit:checkpoint')
                ->expectsOutputToContain('The checkpoints of "posts_audit" could not be appended')
                ->assertExitCode(1)
            ;
        } finally {
            @unlink(self::anchorPath());
        }
    }

    #[DefineEnvironment('timestampAndAnchor')]
    public function testTheCheckpointsOfATableThatCannotBeSealedAreStillTimestampedAndAnchored(): void
    {
        $this->writePosts();
        $adoption = static fn (?int $value): int => DB::connection('testing')->table('audit_chain')->where('audit_table', 'posts_audit')->update(['adoption' => $value]);

        try {
            // never sealed: nothing to timestamp nor to anchor, even without the copy
            $adoption(1);
            $this->artisan('audit:checkpoint')
                ->expectsOutputToContain('The audit table "posts_audit" could not be sealed:')
                ->doesntExpectOutputToContain('The anchored copy does not exist')
                ->expectsTable(['Audit table', 'Checkpoint', 'Sealed entry', 'Key', 'Timestamps added'], [['posts_audit', 'not sealed', '-', '-', 0]])
                ->assertExitCode(1)
            ;

            // sealed earlier, but neither timestamped nor anchored, then refused (an adoption in progress)
            $adoption(null);
            touch(self::anchorPath());
            $manager = new IntegrityManager($this->app->make(EloquentProvider::class));
            $manager->seal('posts_audit');
            file_put_contents(self::anchorPath(), '');
            $this->writePosts();
            $adoption(1);

            $this->artisan('audit:checkpoint')
                ->expectsOutputToContain('The audit table "posts_audit" could not be sealed:')
                ->expectsOutputToContain('1 checkpoint(s) of "posts_audit"')
                ->expectsTable(['Audit table', 'Checkpoint', 'Sealed entry', 'Key', 'Timestamps added'], [['posts_audit', 'not sealed', '-', '-', 1]])
                ->assertExitCode(1)
            ;
            $checkpoints = $manager->getCheckpoints('posts_audit');
            $this->assertCount(1, $checkpoints);
            $this->assertTrue($checkpoints[0]->isTimestampedBy('fake'));
            $this->assertSame([$checkpoints[0]->id], \array_map(static fn (Checkpoint $checkpoint): ?int => $checkpoint->id, new NdjsonCheckpointLog(self::anchorPath())->read()));
        } finally {
            @unlink(self::anchorPath());
        }
    }

    #[DefineEnvironment('timestampWithAnAuthorityThatIsDown')]
    public function testACheckpointThatAnAuthorityMissedIsTimestampedByTheNextRun(): void
    {
        $this->writePosts();
        $keyId = KeyPair::keyId(self::keyPair()->publicKey);

        $this->artisan('audit:checkpoint')
            ->expectsOutputToContain('The checkpoints of "posts_audit" could not all be timestamped:')
            ->expectsTable(['Audit table', 'Checkpoint', 'Sealed entry', 'Key', 'Timestamps added'], [['posts_audit', 1, 3, $keyId, 0]])
            ->assertExitCode(1)
        ;

        $authority = $this->app->make(FakeTimestampAuthority::class);
        $authority->fails = false;
        $this->artisan('audit:checkpoint')
            ->expectsTable(['Audit table', 'Checkpoint', 'Sealed entry', 'Key', 'Timestamps added'], [['posts_audit', 'already sealed', '-', '-', 1]])
            ->assertExitCode(0)
        ;
    }

    #[DefineEnvironment('timestampWithAnUnexpectedFailure')]
    public function testATableThatCannotBeTimestampedIsStillListed(): void
    {
        $this->writePosts();

        $this->artisan('audit:checkpoint')
            ->expectsOutputToContain('The checkpoints of "posts_audit" could not be timestamped: Unexpected')
            ->expectsTable(['Audit table', 'Checkpoint', 'Sealed entry', 'Key', 'Timestamps added'], [['posts_audit', 1, 3, KeyPair::keyId(self::keyPair()->publicKey), 0]])
            ->assertExitCode(1)
        ;
    }

    #[DefineEnvironment('chainWithoutKey')]
    public function testAdoptRefusesToSealWithoutSigningKey(): void
    {
        DB::connection('testing')->table('posts_audit')->insert(['schema_version' => 2, 'type' => 'update', 'object_id' => 'old', 'diffs' => '{}', 'created_at' => '2026-01-01 00:00:00']);
        $this->writePosts();

        $this->artisan('audit:integrity:adopt', ['--seal' => true])
            ->expectsOutputToContain('integrity_signing_key')
            ->assertExitCode(1)
        ;
        $this->assertSame(1, DB::connection('testing')->table('posts_audit')->whereNull('hash')->count(), 'Refused before anything is adopted.');
        // a dry run seals nothing: it needs no key
        $this->artisan('audit:integrity:adopt', ['--seal' => true, '--dry-run' => true])
            ->expectsTable(['Audit table', 'Old entries to chain', 'Entries to link again', 'Seal'], [['posts_audit', 1, 3, '-']])
            ->doesntExpectOutputToContain('Adopted')
            ->assertExitCode(0)
        ;
        $this->assertSame(0, DB::connection('testing')->table('audit_checkpoint')->count());
    }

    #[DefineEnvironment('chainNothing')]
    public function testAdoptDoesNothingWithoutChainedTable(): void
    {
        $this->artisan('audit:integrity:adopt', ['--seal' => true])
            ->expectsOutputToContain('No audit table is chained')
            ->assertExitCode(0)
        ;
    }

    public function testAdoptTakesTheModelsWithALeadingBackslash(): void
    {
        $this->writePosts();

        $this->artisan('audit:integrity:adopt', ['models' => ['\\'.Post::class]])
            ->expectsTable(['Audit table', 'Old entries chained', 'Entries linked again', 'Seal'], [['posts_audit', 0, 0, '-']])
            ->assertExitCode(0)
        ;
    }

    public function testAnAdoptedTableWhoseSealIsNotPublishedIsListedWithItsCheckpoint(): void
    {
        $this->writePosts();
        Event::listen(static function (CheckpointCreatedEvent $event): never {
            throw new \RuntimeException('Unreachable storage.');
        });

        $this->artisan('audit:integrity:adopt', ['--seal' => true])
            ->expectsOutputToContain('The seal checkpoint #1 of the audit table "posts_audit" is stored')
            ->expectsTable(['Audit table', 'Old entries chained', 'Entries linked again', 'Seal'], [['posts_audit', 0, 0, '#1']])
            ->doesntExpectOutputToContain('Adopted')
            ->assertExitCode(1)
        ;
    }

    public function testAnAdoptionThatStoppedCanBeAbandoned(): void
    {
        foreach (['PT2M', 'PT1M'] as $age) {
            DB::connection('testing')->table('posts_audit')->insert(['schema_version' => 2, 'type' => 'update', 'object_id' => 'old', 'diffs' => '{}', 'created_at' => new \DateTimeImmutable()->sub(new \DateInterval($age))->format('Y-m-d H:i:s')]);
        }

        $this->writePosts();
        DB::connection('testing')->statement("CREATE TRIGGER stopped AFTER UPDATE OF hash ON posts_audit WHEN NEW.id = 2 BEGIN SELECT RAISE(ABORT, 'disk full'); END");

        $this->artisan('audit:integrity:adopt', ['--batch-size' => '1'])
            ->expectsOutputToContain('The adoption of "posts_audit" is in progress')
            ->assertExitCode(1)
        ;
        $manager = new IntegrityManager($this->app->make(EloquentProvider::class));
        $this->assertTrue($manager->hasAdoptionInProgress('posts_audit'));

        foreach (['--seal', '--dry-run'] as $option) {
            $this->artisan('audit:integrity:adopt', ['--abandon' => true, $option => true])
                ->expectsOutputToContain('--abandon cannot be combined with --dry-run or --seal.')
                ->assertExitCode(2)
            ;
        }

        DB::connection('testing')->statement("CREATE TRIGGER kept BEFORE UPDATE OF adoption ON audit_chain BEGIN SELECT RAISE(ABORT, 'read only'); END");
        $this->artisan('audit:integrity:adopt', ['--abandon' => true])
            ->expectsOutputToContain('The adoption of the audit table "posts_audit" could not be abandoned:')
            ->assertExitCode(1)
        ;
        $this->assertTrue($manager->hasAdoptionInProgress('posts_audit'));
        $this->assertSame(0, DB::connection('testing')->table('posts_audit')->where('object_id', '=', 'old')->whereNotNull('hash')->count(), 'The old entries are unchained by batches before the adoption is cleared.');
        DB::connection('testing')->statement('DROP TRIGGER kept');

        $this->artisan('audit:integrity:adopt', ['--abandon' => true])
            ->expectsTable(['Audit table', 'Old entries unchained again'], [['posts_audit', 0]])
            ->expectsOutput('Abandoned: the old entries are out of the chain again, run audit:verify to check the tables.')
            ->assertExitCode(0)
        ;
        $this->assertFalse($manager->hasAdoptionInProgress('posts_audit'));
        $report = $manager->verify('posts_audit');
        $this->assertTrue($report->isValid());
        $this->assertSame(2, $report->entriesBeforeActivation);

        $this->artisan('audit:integrity:adopt', ['--abandon' => true])
            ->expectsTable(['Audit table', 'Old entries unchained again'], [['posts_audit', 'no adoption in progress']])
            ->assertExitCode(0)
        ;
    }

    public function testAnAdoptionIsAbandonedByBatchesOfTheBatchSize(): void
    {
        foreach (['PT2M', 'PT1M'] as $age) {
            DB::connection('testing')->table('posts_audit')->insert(['schema_version' => 2, 'type' => 'update', 'object_id' => 'old', 'diffs' => '{}', 'created_at' => new \DateTimeImmutable()->sub(new \DateInterval($age))->format('Y-m-d H:i:s')]);
        }

        $this->writePosts();
        // the old entries chained by a run that could not link the others
        $rows = DB::connection('testing')->table('posts_audit')->where('object_id', '=', 'old')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
        DB::connection('testing')->table('audit_chain')->where('audit_table', '=', 'posts_audit')->update(['adoption' => $rows[1]['id']]);
        $previous = EntryHasher::GENESIS;
        foreach ($rows as $row) {
            $hash = EntryHasher::hash($row, $previous);
            DB::connection('testing')->table('posts_audit')->where('id', '=', $row['id'])->update(['hash' => $hash, 'previous_hash' => $previous]);
            $previous = $hash;
        }

        $batches = 0;
        DB::connection('testing')->listen(static function (QueryExecuted $query) use (&$batches): void {
            if (str_starts_with($query->sql, 'select "id" from "posts_audit"')) {
                ++$batches;
            }
        });

        $this->artisan('audit:integrity:adopt', ['--abandon' => true, '--batch-size' => '1'])
            ->expectsTable(['Audit table', 'Old entries unchained again'], [['posts_audit', 2]])
            ->assertExitCode(0)
        ;
        $this->assertSame(3, $batches, 'One entry per batch, then the batch that finds none left.');
    }

    public function testAnAdoptedTableThatCannotBeSealedIsReported(): void
    {
        $this->writePosts();
        DB::connection('testing')->statement("CREATE TRIGGER no_room BEFORE INSERT ON audit_checkpoint BEGIN SELECT RAISE(ABORT, 'no room left'); END");

        $this->artisan('audit:integrity:adopt', ['--seal' => true])
            ->expectsOutputToContain('The audit table "posts_audit" was adopted but could not be sealed:')
            ->expectsTable(['Audit table', 'Old entries chained', 'Entries linked again', 'Seal'], [['posts_audit', 0, 0, 'failed']])
            ->assertExitCode(1)
        ;
    }

    #[DefineEnvironment('keepTheLastEntry')]
    public function testTheRetentionKeepsTheChainVerifiable(): void
    {
        $this->writePosts();

        $this->artisan('audit:clean', ['--policies' => true, '--force' => true])->assertExitCode(0);

        $this->assertSame([3], DB::connection('testing')->table('posts_audit')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all());
        $this->assertSame('prune', DB::connection('testing')->table('audit_checkpoint')->value('kind'));
        $this->artisan('audit:verify')
            ->expectsOutput('The chain is intact.')
            ->assertExitCode(0)
        ;
    }

    #[DefineEnvironment('chainWithoutKey')]
    public function testASealNeedsASigningKey(): void
    {
        $this->writePosts();

        $this->artisan('audit:checkpoint')->assertExitCode(1);
        $this->assertSame(0, DB::connection('testing')->table('audit_checkpoint')->count());
    }

    public function testAKeyPairIsGenerated(): void
    {
        $this->assertSame(0, Artisan::call('audit:integrity:keygen'));
        $lines = explode("\n", Artisan::output());

        $this->assertSame(SODIUM_CRYPTO_SIGN_SECRETKEYBYTES, mb_strlen((string) base64_decode($lines[1], true), '8bit'));
        $this->assertSame(SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, mb_strlen((string) base64_decode($lines[4], true), '8bit'));
        $this->assertSame('Key id: '.KeyPair::keyId($lines[4]), $lines[6]);
    }

    protected function chainThePosts(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true]]);
        $app['config']->set('auditor.integrity', ['enabled' => true, 'signing_key' => self::keyPair()->secretKey]);
    }

    protected function timestampAndAnchor(Application $app): void
    {
        $app['config']->set('auditor.integrity.timestamp.authorities', [['class' => FakeTimestampAuthority::class]]);
        $app['config']->set('auditor.integrity.anchor.path', self::anchorPath());
    }

    protected function timestampWithAnAuthorityThatIsDown(Application $app): void
    {
        $app->singleton(FakeTimestampAuthority::class, static fn (): FakeTimestampAuthority => new FakeTimestampAuthority('down', fails: true));
        $app['config']->set('auditor.integrity.timestamp.authorities', [['class' => FakeTimestampAuthority::class]]);
    }

    protected function timestampWithAnUnexpectedFailure(Application $app): void
    {
        $app['config']->set('auditor.integrity.timestamp.authorities', [['class' => ThrowingTimestampAuthority::class]]);
    }

    protected function chainThePostsAndTheUsers(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true], User::class => ['enabled' => true]]);
    }

    protected function keepTheLastEntry(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true, 'max_entries' => 1]]);
    }

    protected function verifyKeysOnly(Application $app): void
    {
        $app['config']->set('auditor.integrity', ['enabled' => true, 'verify_keys' => [self::keyPair()->publicKey]]);
    }

    protected function chainNothing(Application $app): void
    {
        $app['config']->set('auditor.integrity', false);
    }

    protected function chainWithoutKey(Application $app): void
    {
        $app['config']->set('auditor.integrity', true);
    }

    private function createUserTable(): void
    {
        DB::connection('testing')->getSchemaBuilder()->create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('email');
            $table->timestamps();
        });
    }

    /**
     * The output without the line breaks of SymfonyStyle.
     */
    private static function flat(string $output): string
    {
        return (string) preg_replace('/\s+/', ' ', $output);
    }

    private static function anchorPath(): string
    {
        return sys_get_temp_dir().'/dh_auditor_laravel_anchor_'.getmypid().'.ndjson';
    }

    private static function keyPair(): KeyPair
    {
        return self::$keyPair ??= KeyPair::generate();
    }

    private function writePosts(): void
    {
        $post = Post::create(['title' => 'First', 'body' => 'One']);
        $post->update(['title' => 'First, again']);
        Post::create(['title' => 'Second', 'body' => 'Two']);
    }
}
