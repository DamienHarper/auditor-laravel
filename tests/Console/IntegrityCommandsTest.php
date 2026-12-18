<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Console;

use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\KeyPair;
use DH\AuditorLaravel\Console\CreateCheckpointCommand;
use DH\AuditorLaravel\Console\GenerateIntegrityKeyCommand;
use DH\AuditorLaravel\Console\VerifyAuditLogsCommand;
use DH\AuditorLaravel\Tests\Fixtures\Console\BufferedConsoleOutput;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * audit:verify, audit:checkpoint and audit:integrity:keygen on the chained audit table of the posts.
 *
 * @internal
 */
#[DefineEnvironment('chainThePosts')]
#[CoversClass(VerifyAuditLogsCommand::class)]
#[CoversClass(CreateCheckpointCommand::class)]
#[CoversClass(GenerateIntegrityKeyCommand::class)]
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
        foreach (['posts_audit', 'users_audit', 'users', 'audit_chain', 'audit_checkpoint'] as $table) {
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

        $this->assertSame(['valid' => true, 'tables' => []], json_decode($output->fetch(), true, flags: JSON_THROW_ON_ERROR));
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

    public function testTheLastEntryIsSealedOnce(): void
    {
        $this->writePosts();
        $checkpoints = [];
        Event::listen(static function (CheckpointCreatedEvent $event) use (&$checkpoints): void {
            $checkpoints[] = $event->checkpoint;
        });

        $this->artisan('audit:checkpoint')
            ->expectsTable(['Audit table', 'Checkpoint', 'Sealed entry', 'Key'], [['posts_audit', 1, 3, KeyPair::keyId(self::keyPair()->publicKey)]])
            ->assertExitCode(0)
        ;
        $this->artisan('audit:checkpoint')
            ->expectsTable(['Audit table', 'Checkpoint', 'Sealed entry', 'Key'], [['posts_audit', 'already sealed', '-', '-']])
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
            ->expectsTable(['Audit table', 'Checkpoint', 'Sealed entry', 'Key'], [['posts_audit', 1, 3, $keyId], ['users_audit', 2, 1, $keyId]])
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
            ->expectsTable(['Audit table', 'Checkpoint', 'Sealed entry', 'Key'], [['users_audit', 1, 1, KeyPair::keyId(self::keyPair()->publicKey)]])
            ->assertExitCode(1)
        ;
        $this->assertSame(0, DB::connection('testing')->table('audit_checkpoint')->where('audit_table', 'posts_audit')->count());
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

    protected function chainThePostsAndTheUsers(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true], User::class => ['enabled' => true]]);
    }

    protected function keepTheLastEntry(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true, 'max_entries' => 1]]);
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
