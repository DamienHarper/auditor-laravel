<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Blame;

use DH\Auditor\Configuration;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\Blame\ConsoleBlame;
use DH\AuditorLaravel\Tests\Fixtures\Commands\ImportCommand;
use DH\AuditorLaravel\Tests\Fixtures\Commands\OuterCommand;
use DH\AuditorLaravel\Tests\Fixtures\Commands\ProbeCommand;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The changes made by an Artisan command are blamed on the command.
 *
 * @internal
 */
#[CoversClass(ConsoleBlame::class)]
final class ConsoleBlameTest extends TestCase
{
    use WithConsoleEvents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();

        $kernel = $this->app->make(Kernel::class);
        foreach ([new ImportCommand(), new OuterCommand(), new ProbeCommand()] as $command) {
            $kernel->registerCommand($command);
        }

        $this->artisan('audit:schema:update')->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        DB::connection('testing')->getSchemaBuilder()->dropIfExists('posts_audit');
        $this->dropPostTable();
        parent::tearDown();
    }

    public function testChangesOfACommandAreBlamedOnIt(): void
    {
        $this->artisan('app:import')->assertExitCode(0);

        $entry = $this->entries()[0];
        $this->assertSame('app:import', $entry->userId);
        $this->assertSame('app:import', $entry->username);
        $this->assertSame(['type' => 'console', 'label' => 'app:import'], $entry->via);
    }

    public function testTheUserProviderAndTheContextAreRestoredAfterTheCommand(): void
    {
        $configuration = $this->app->make(Configuration::class);
        $userProvider = $configuration->getUserProvider();

        $this->artisan('app:import')->assertExitCode(0);
        Post::create(['title' => 'After']);

        $this->assertSame($userProvider, $configuration->getUserProvider());
        $this->assertTrue($configuration->getBlameContextStack()->isEmpty());
        $entry = $this->entries()[0];
        $this->assertNull($entry->userId);
        $this->assertNull($entry->via);
    }

    public function testACommandCalledFromAnotherIsBlamedThenTheOuterOneAgain(): void
    {
        $this->artisan('app:outer')->assertExitCode(0);

        [$outer, $inner] = $this->entries();
        $this->assertSame('app:import', $inner->userId);
        $this->assertSame(['type' => 'console', 'label' => 'app:import'], $inner->via);
        $this->assertSame('app:outer', $outer->userId);
        $this->assertSame(['type' => 'console', 'label' => 'app:outer'], $outer->via);
    }

    public function testTheEndOfAnotherCommandDoesNotEndTheCurrentOne(): void
    {
        $this->artisan('app:probe')->assertExitCode(0);

        $entry = $this->entries()[0];
        $this->assertSame('app:probe', $entry->userId);
        $this->assertSame(['type' => 'console', 'label' => 'app:probe'], $entry->via);
    }

    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true]]);
    }

    /**
     * @return list<Entry>
     */
    private function entries(): array
    {
        return array_values($this->app->make(Reader::class)->createQuery(Post::class)->execute());
    }
}
