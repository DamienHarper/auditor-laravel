<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Console;

use DH\AuditorLaravel\Console\McpServerCommand;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\Mcp\McpTestTrait;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Auth;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The audit:mcp command, driven over stdio as an MCP client does, as auditor-bundle's McpServerCommandTest.
 *
 * @internal
 */
#[CoversClass(McpServerCommand::class)]
#[DefineEnvironment('enableTheMcpServer')]
final class McpServerCommandTest extends TestCase
{
    use McpTestTrait;

    private User $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMcpModels();

        $this->alice = User::create(['name' => 'Alice', 'email' => 'alice@example.com']);
        Post::create(['title' => 'First post']);
    }

    protected function tearDown(): void
    {
        $this->tearDownMcpModels();
        parent::tearDown();
    }

    public function testWithoutUserOnlyModelsWithoutRolesAreRead(): void
    {
        [$status, $responses] = $this->exchange([]);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame([User::class], array_column($responses[2]['result']['structuredContent']['entities'], 'name'));
    }

    public function testTheServerReadsAsTheUserOfTheEmail(): void
    {
        [$status, $responses] = $this->exchange(['--user' => 'alice@example.com']);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame([Post::class, User::class], array_column($responses[2]['result']['structuredContent']['entities'], 'name'));
        $this->assertNull(Auth::user(), 'The user is forgotten when the server stops.');
    }

    public function testTheServerReadsAsTheUserOfTheIdOnItsGuard(): void
    {
        [$status, $responses] = $this->exchange(['--user' => (string) $this->alice->id, '--guard' => 'admin']);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame([Post::class, User::class], array_column($responses[2]['result']['structuredContent']['entities'], 'name'), 'The guard of the user is the one the role checker reads.');
        $this->assertSame('web', Auth::getDefaultDriver(), 'The default guard is put back when the server stops.');
        $this->assertNull(Auth::guard('admin')->user());
    }

    public function testAGuardWithoutUserProvider(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--user' => 'alice@example.com', '--guard' => 'header']));
        $this->assertStringContainsString('The guard "header" has no user provider to find the user of the --user option.', $tester->getDisplay());
    }

    #[DefineEnvironment('logTheSdk')]
    public function testTheMessagesOfTheSdkGoToTheLogChannel(): void
    {
        [$status] = $this->exchange([]);

        $this->assertSame(Command::SUCCESS, $status);
        $logger = $this->app->make('log')->channel('mcp')->getLogger();
        $this->assertInstanceOf(Logger::class, $logger);
        $handler = $logger->getHandlers()[0] ?? null;
        $this->assertInstanceOf(TestHandler::class, $handler);
        $this->assertTrue($handler->hasInfoThatContains('Running server'), 'The SDK logs to the channel.');
    }

    public function testWithoutLogChannelNothingIsLogged(): void
    {
        $this->app['config']->set('logging.channels.mcp', ['driver' => 'monolog', 'handler' => TestHandler::class]);
        $this->app['config']->set('logging.default', 'mcp');

        $this->exchange([]);

        $handler = $this->app->make('log')->channel('mcp')->getLogger()->getHandlers()[0] ?? null;
        $this->assertInstanceOf(TestHandler::class, $handler);
        $this->assertFalse($handler->hasInfoThatContains('Running server'));
    }

    public function testUnknownUser(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--user' => 'nobody@example.com']));
        $this->assertStringContainsString('User "nobody@example.com" not found.', $tester->getDisplay());
        $this->assertSame(Command::FAILURE, $tester->execute(['--user' => '999']));
    }

    public function testAnIdentifierTheDatabaseRefuses(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--user' => 'jane', '--guard' => 'broken']));
        $this->assertStringContainsString('User "jane" not found.', $tester->getDisplay());
    }

    public function testUnknownGuard(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--user' => 'alice@example.com', '--guard' => 'nope']));
        $this->assertStringContainsString('Auth guard [nope] is not defined.', $tester->getDisplay());
    }

    public function testTheCommandIsRegistered(): void
    {
        $this->assertArrayHasKey('audit:mcp', $this->app->make(Kernel::class)->all());
    }

    protected function logTheSdk(Application $app): void
    {
        $app['config']->set('logging.channels.mcp', ['driver' => 'monolog', 'handler' => TestHandler::class]);
        $app['config']->set('auditor.mcp.log_channel', 'mcp');
    }

    private function tester(): CommandTester
    {
        $command = $this->app->make(McpServerCommand::class);
        $command->setLaravel($this->app);

        return new CommandTester($command);
    }

    /**
     * Runs the command on an initialization and a call of list_audited_entities, returns its status and the responses.
     *
     * @param array<string, string> $options
     *
     * @return array{int, array<int, array<string, mixed>>}
     */
    private function exchange(array $options): array
    {
        $input = fopen('php://memory', 'w+');
        $file = tempnam(sys_get_temp_dir(), 'audit-mcp');
        \assert(false !== $input && false !== $file);
        $output = fopen($file, 'w');
        \assert(false !== $output);

        foreach ([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1.0']]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'list_audited_entities', 'arguments' => new \stdClass()]],
        ] as $message) {
            fwrite($input, json_encode($message, JSON_THROW_ON_ERROR)."\n");
        }

        rewind($input);

        $command = $this->app->make(McpServerCommand::class);
        $command->setLaravel($this->app);
        $command->setStreams($input, $output);
        $status = new CommandTester($command)->execute($options);

        $responses = [];
        foreach (explode("\n", (string) file_get_contents($file)) as $line) {
            if ('' !== mb_trim($line)) {
                $response = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                $this->assertIsArray($response);
                if (\is_int($response['id'] ?? null)) {
                    $responses[$response['id']] = $response;
                }
            }
        }

        unlink($file);

        return [$status, $responses];
    }
}
