<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Blame;

use DH\Auditor\Configuration;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\Blame\ConsoleBlame;
use DH\AuditorLaravel\Tests\Fixtures\Commands\ImportCommand;
use DH\AuditorLaravel\Tests\Fixtures\Commands\LeakyCommand;
use DH\AuditorLaravel\Tests\Fixtures\Commands\OuterCommand;
use DH\AuditorLaravel\Tests\Fixtures\Commands\ProbeCommand;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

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
        foreach ([new ImportCommand(), new OuterCommand(), new ProbeCommand(), new LeakyCommand()] as $command) {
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

    public function testContextsLeftByACommandGoWithIt(): void
    {
        $configuration = $this->app->make(Configuration::class);
        $userProvider = $configuration->getUserProvider();

        $this->artisan('app:leaky')->assertExitCode(0);

        $this->assertTrue($configuration->getBlameContextStack()->isEmpty());
        $this->assertSame($userProvider, $configuration->getUserProvider());
    }

    public function testTheEndOfAnOuterCommandEndsTheCommandsStartedInIt(): void
    {
        $configuration = $this->app->make(Configuration::class);
        $userProvider = $configuration->getUserProvider();
        $consoleBlame = $this->app->make(ConsoleBlame::class);
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $consoleBlame->onCommandStarting(new CommandStarting('app:outer', $input, $output));
        $consoleBlame->onCommandStarting(new CommandStarting('app:import', $input, $output));
        $consoleBlame->onCommandFinished(new CommandFinished('app:outer', $input, $output, 1));

        $this->assertTrue($configuration->getBlameContextStack()->isEmpty());
        $this->assertSame($userProvider, $configuration->getUserProvider());

        // both have ended: their end, raised again, restores nothing
        $custom = static fn (): null => null;
        $configuration->setUserProvider($custom);
        $consoleBlame->onCommandFinished(new CommandFinished('app:import', $input, $output, 0));
        $consoleBlame->onCommandFinished(new CommandFinished('app:outer', $input, $output, 0));
        $this->assertSame($custom, $configuration->getUserProvider());
    }

    public function testACommandCalledFromAnHttpRequestKeepsTheUserOfTheRequest(): void
    {
        new \ReflectionProperty($this->app, 'isRunningInConsole')->setValue($this->app, false);
        $user = new User(['email' => 'jane@example.com']);
        $user->id = 42;

        $this->actingAs($user)->post('/rebuild')->assertOk();

        $entry = $this->entries()[0];
        $this->assertSame('42', (string) $entry->userId);
        $this->assertNull($entry->via);
    }

    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true]]);
    }

    #[\Override]
    protected function defineRoutes($router): void
    {
        $router->post('/rebuild', static function (): string {
            Artisan::call('app:import');

            return 'ok';
        });
    }

    /**
     * @return list<Entry>
     */
    private function entries(): array
    {
        return array_values($this->app->make(Reader::class)->createQuery(Post::class)->execute());
    }
}
