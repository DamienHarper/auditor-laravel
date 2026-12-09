<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Console;

use DH\AuditorLaravel\Console\ExportAuditLogsCommand;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @internal
 */
#[CoversClass(ExportAuditLogsCommand::class)]
#[DefineEnvironment('auditPostsAndUsers')]
final class ExportAuditLogsCommandTest extends TestCase
{
    private string $path;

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
        $this->path = sys_get_temp_dir().'/auditor-export-'.uniqid('', true);
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }

        $schema = DB::connection('testing')->getSchemaBuilder();
        $schema->dropIfExists('posts_audit');
        $schema->dropIfExists('users_audit');
        $schema->dropIfExists('users');
        $this->dropPostTable();
        parent::tearDown();
    }

    public function testEveryModelIsExportedAsNdjsonByDefault(): void
    {
        $post = Post::create(['title' => 'First']);
        $post->update(['title' => 'Second']);

        $user = User::create(['name' => 'User', 'email' => 'user@example.com']);

        $entries = $this->ndjson(['--anonymize' => false]);

        $this->assertSame([['update', (string) $post->id], ['insert', (string) $post->id], ['insert', (string) $user->id]], array_map(
            static fn (array $entry): array => [$entry['type'], (string) $entry['object_id']],
            $entries,
        ));
        $diffs = $entries[0]['diffs'];
        $this->assertIsArray($diffs);
        $this->assertIsArray($diffs['title']);
        $this->assertSame(['First', 'Second'], [$diffs['title']['old'], $diffs['title']['new']]);
    }

    public function testTheModelsAndFiltersSelectTheEntries(): void
    {
        $first = Post::create(['title' => 'First']);
        $second = Post::create(['title' => 'Second']);
        DB::connection('testing')->table('posts_audit')->where('object_id', (string) $first->id)->update(['blame_id' => '7']);
        User::create(['name' => 'User', 'email' => 'user@example.com']);

        $this->assertSame([(string) $second->id, (string) $first->id], array_column($this->ndjson(['models' => ['\\'.Post::class, Post::class]]), 'object_id'));
        $this->assertSame([(string) $second->id], array_column($this->ndjson(['models' => [Post::class], '--id' => (string) $second->id]), 'object_id'));
        $this->assertSame([(string) $first->id], array_column($this->ndjson(['models' => [Post::class], '--blame-id' => '7']), 'object_id'));
    }

    public function testTheDatesAreReadInTheAuditorTimezone(): void
    {
        $post = Post::create(['title' => 'Post']);
        // stored in the auditor timezone (UTC+14), while PHP's default timezone is UTC
        DB::connection('testing')->table('posts_audit')->update(['created_at' => '2026-01-10 12:00:00']);

        $this->assertSame([(string) $post->id], array_column($this->ndjson(['--from' => '2026-01-10 11:00:00', '--to' => '2026-01-10 13:00:00']), 'object_id'));
        $this->assertSame([], $this->ndjson(['--from' => '2026-01-10 13:00:00']));
        $this->assertSame([], $this->ndjson(['--to' => '2026-01-10 11:00:00']));
        // empty options (an unset variable in a script) filter nothing
        $this->assertSame([(string) $post->id], array_column($this->ndjson(['--from' => '', '--to' => '', '--id' => '']), 'object_id'));
    }

    public function testTheBlameIsLeftOutWithAnonymize(): void
    {
        Post::create(['title' => 'Post']);
        DB::connection('testing')->table('posts_audit')->update(['blame_id' => '7', 'blame' => '{"username":"jane","user_fqdn":null,"user_firewall":"web","ip":"10.0.0.1"}']);

        $this->assertSame('7', (string) $this->ndjson()[0]['blame_id']);
        $entry = $this->ndjson(['--anonymize' => true])[0];
        $this->assertNull($entry['blame_id']);
        $this->assertStringNotContainsString('jane', (string) json_encode($entry));
        $this->assertStringNotContainsString('10.0.0.1', (string) json_encode($entry));
    }

    public function testJsonAndCsvAreWrittenToTheOutputFile(): void
    {
        Post::create(['title' => 'Post, "quoted"']);

        $this->artisan('audit:export', ['--format' => 'json', '--output' => $this->path])
            ->expectsOutput(\sprintf('1 entry exported to %s.', $this->path))
            ->assertExitCode(0)
        ;
        $json = json_decode((string) file_get_contents($this->path), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($json);
        $this->assertCount(1, $json);

        $this->artisan('audit:export', ['--format' => 'csv', '--output' => $this->path])->assertExitCode(0);
        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($this->path))));
        $this->assertCount(2, $lines);
        $this->assertStringStartsWith('id,', $lines[0]);
        $this->assertStringContainsString('Post, \""quoted\""', $lines[1]);
    }

    public function testAnExportWithoutEntryStillCreatesTheFile(): void
    {
        $this->artisan('audit:export', ['--format' => 'csv', '--output' => $this->path])
            ->expectsOutput(\sprintf('0 entries exported to %s.', $this->path))
            ->assertExitCode(0)
        ;

        $this->assertFileExists($this->path);
        $this->assertSame('', file_get_contents($this->path));
    }

    public function testAnInvalidFormatIsRefusedWithoutCreatingTheFile(): void
    {
        Post::create(['title' => 'Post']);

        $this->artisan('audit:export', ['--format' => 'xml', '--output' => $this->path])
            ->expectsOutput('Invalid format "xml". Allowed formats: ndjson, json, csv.')
            ->assertExitCode(1)
        ;

        $this->assertFileDoesNotExist($this->path);
    }

    #[TestWith(['--from'])]
    #[TestWith(['--to'])]
    public function testAnInvalidDateIsRefused(string $option): void
    {
        $output = $this->consoleOutput();

        $this->assertSame(1, Artisan::call('audit:export', [$option => 'someday'], $output));

        $this->assertSame(\sprintf('Invalid date for %s: "someday". Use a date such as 2026-01-31 or 2026-01-31 23:59:59.', $option), mb_trim($output->getErrorOutput()->fetch()));
    }

    public function testAnUnknownModelIsRefused(): void
    {
        $this->artisan('audit:export', ['models' => ['App\Models\NonExistent'], '--output' => $this->path])
            ->expectsOutput('Entity App\Models\NonExistent is not auditable.')
            ->assertExitCode(1)
        ;

        $this->assertFileDoesNotExist($this->path);
    }

    public function testAnUnwritableOutputFileIsRefused(): void
    {
        Post::create(['title' => 'Post']);
        $path = $this->path.'/missing/audit.ndjson';

        $this->artisan('audit:export', ['--output' => $path])
            ->expectsOutput(\sprintf('Cannot open the output file "%s".', $path))
            ->assertExitCode(1)
        ;
    }

    public function testTheStandardOutputHoldsTheExportOnly(): void
    {
        Post::create(['title' => 'Post']);
        $output = $this->consoleOutput();

        $this->assertSame(1, Artisan::call('audit:export', ['--format' => 'xml'], $output));
        $this->assertSame('', $output->fetch());
        $this->assertStringContainsString('Invalid format "xml".', (string) $output->getErrorOutput()->fetch());

        // -q and --silent leave the entries in
        $this->assertSame(0, Artisan::call('audit:export', ['--quiet' => true], $output));
        $this->assertStringContainsString('"type":"insert"', $output->fetch());
        $this->assertSame(0, Artisan::call('audit:export', ['--silent' => true], $output));
        $this->assertStringContainsString('"type":"insert"', $output->fetch());
    }

    public function testAnyFailurePartWayDeletesTheOutputFile(): void
    {
        Post::create(['title' => 'Post']);
        User::create(['name' => 'User', 'email' => 'user@example.com']);
        // an error the command does not handle: rethrown, the file deleted all the same
        DB::connection('testing')->table('users_audit')->update(['created_at' => 'not a date']);

        try {
            Artisan::call('audit:export', ['models' => [Post::class, User::class], '--format' => 'json', '--output' => $this->path]);
            $this->fail('The export should fail.');
        } catch (\Exception $exception) {
            $this->assertNotInstanceOf(\RuntimeException::class, $exception);
        }

        $this->assertFileDoesNotExist($this->path);
    }

    public function testAFailurePartWayDeletesTheOutputFile(): void
    {
        Post::create(['title' => 'Post']);
        User::create(['name' => 'User', 'email' => 'user@example.com']);
        // the users are read after the posts are written
        DB::connection('testing')->getSchemaBuilder()->drop('users_audit');

        $this->assertSame(1, Artisan::call('audit:export', ['models' => [Post::class, User::class], '--format' => 'json', '--output' => $this->path]));

        $this->assertStringContainsString('users_audit', Artisan::output());
        $this->assertFileDoesNotExist($this->path);
    }

    #[DefineEnvironment('restrictPosts')]
    public function testTheViewRolesApply(): void
    {
        Post::create(['title' => 'Post']);
        $user = User::create(['name' => 'User', 'email' => 'user@example.com']);

        // without models, the models the user may not view are left out, and listed on the error output
        $output = $this->consoleOutput();
        $this->assertSame(0, Artisan::call('audit:export', [], $output));
        $this->assertSame([(string) $user->id], array_column(array_map(static fn (string $line): array => (array) json_decode($line, true), array_values(array_filter(explode("\n", $output->fetch())))), 'object_id'));
        $this->assertSame(\sprintf('Left out, you may not view their entries: %s.', Post::class), mb_trim($output->getErrorOutput()->fetch()));
        // nothing to say when every model can be read
        $this->assertSame(0, Artisan::call('audit:export', ['models' => [User::class]], $output));
        $this->assertSame('', $output->getErrorOutput()->fetch());

        $this->artisan('audit:export', ['models' => [Post::class]])
            ->expectsOutput(\sprintf('You are not allowed to access audits of "%s" entity.', Post::class))
            ->assertExitCode(1)
        ;
    }

    protected function auditPostsAndUsers(Application $app): void
    {
        $app['config']->set('app.timezone', 'UTC');
        $app['config']->set('auditor.timezone', 'Pacific/Kiritimati');
        $app['config']->set('auditor.entities', [Post::class => [], User::class => []]);
    }

    protected function restrictPosts(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['roles' => ['view' => ['admin']]], User::class => []]);
    }

    /**
     * A console output whose standard and error outputs are buffers.
     */
    private function consoleOutput(): BufferedOutput&ConsoleOutputInterface
    {
        return new class extends BufferedOutput implements ConsoleOutputInterface {
            private OutputInterface $error;

            public function __construct()
            {
                parent::__construct();
                $this->error = new BufferedOutput();
            }

            public function getErrorOutput(): BufferedOutput
            {
                Assert::assertInstanceOf(BufferedOutput::class, $this->error);

                return $this->error;
            }

            public function setErrorOutput(OutputInterface $error): void
            {
                $this->error = $error;
            }

            public function section(): ConsoleSectionOutput
            {
                throw new \LogicException('Not used.');
            }
        };
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return list<array<string, mixed>>
     */
    private function ndjson(array $arguments = []): array
    {
        $this->assertSame(0, Artisan::call('audit:export', $arguments));

        return array_values(array_map(
            static fn (string $line): array => (array) json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            array_filter(explode("\n", Artisan::output())),
        ));
    }
}
