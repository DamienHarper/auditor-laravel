<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Http;

use DH\Auditor\Auditor;
use DH\Auditor\Mcp\Options;
use DH\AuditorLaravel\Http\Controllers\McpController;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\Mcp\McpTestTrait;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The HTTP endpoint of the MCP server, driven as an MCP client does, as auditor-bundle's McpControllerTest.
 *
 * @internal
 */
#[CoversClass(McpController::class)]
#[DefineEnvironment('enableTheMcpServer')]
final class McpControllerTest extends TestCase
{
    use McpTestTrait;

    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMcpModels();

        $this->alice = User::create(['name' => 'Alice', 'email' => 'alice@example.com']);
        $this->bob = User::create(['name' => 'Bob', 'email' => 'bob@example.com']);
        Post::create(['title' => 'First post']);
        Post::create(['title' => 'Second post']);
    }

    protected function tearDown(): void
    {
        $this->tearDownMcpModels();
        parent::tearDown();
    }

    public function testAnonymousClientsAreRefused(): void
    {
        $response = $this->call('POST', '/audit/mcp', [], [], [], $this->server(), json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], JSON_THROW_ON_ERROR));

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Bearer', $response->headers->get('WWW-Authenticate'));
        $this->assertStringNotContainsString('list_audited_entities', (string) $response->getContent());
    }

    public function testAnonymousStreamsAreRefusedWithTheSameAnswer(): void
    {
        $response = $this->call('GET', '/audit/mcp', [], [], [], ['HTTP_ACCEPT' => 'text/event-stream']);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Bearer', $response->headers->get('WWW-Authenticate'));
    }

    #[DefineEnvironment('turnTheMcpServerOff')]
    public function testNoEndpointWithoutTheMcpServer(): void
    {
        $this->assertFalse(Route::has('auditor.mcp'));
    }

    #[DefineEnvironment('limitTheViewerToADomain')]
    public function testTheEndpointIsOnTheDomainOfTheViewer(): void
    {
        $this->assertSame(404, $this->call('GET', '/audit/mcp')->getStatusCode());
        $this->assertSame('http://admin.example.com/audit/mcp', route('auditor.mcp'));
    }

    #[DefineEnvironment('authenticateOnTheAdminGuard')]
    public function testTheGuardOfTheOptionAuthenticatesTheClient(): void
    {
        $this->actingAs($this->alice, 'admin');
        // the guard of the option is read, not the default one
        Auth::shouldUse('web');
        $this->assertNull(Auth::user());

        $result = $this->mcp($this->tool('list_audited_entities', []));

        $this->assertSame([Post::class, User::class], array_column($result['structuredContent']['entities'], 'name'), 'The role checker reads the user of the guard.');
        $this->assertSame('admin', Auth::getDefaultDriver());
    }

    #[DefineEnvironment('authenticateOnTheAdminGuard')]
    public function testTheUserOfAnotherGuardIsRefused(): void
    {
        $this->actingAs($this->alice);

        $this->assertSame(401, $this->post('/audit/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $this->headers())->getStatusCode());
    }

    public function testTheGateOfTheViewerApplies(): void
    {
        Gate::define('viewAudit', static fn (User $user): bool => 'alice@example.com' === $user->email);

        $this->actingAs($this->bob);
        $this->assertForbidden($this->post('/audit/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $this->headers()));

        $this->actingAs($this->alice);
        $this->assertNotEmpty($this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['tools']);
    }

    #[DefineEnvironment('requireTheAuditorAbility')]
    public function testTheRequiredAbilityWinsOverTheGateOfTheViewer(): void
    {
        Gate::define('viewAudit', static fn (): bool => false);

        $this->actingAs($this->alice);
        $this->assertNotEmpty($this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['tools']);
    }

    public function testToolsAreListed(): void
    {
        $this->actingAs($this->bob);
        $result = $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

        $this->assertSame(['list_audited_entities', 'get_entity_history', 'get_root_history', 'get_transaction', 'search_entries', 'diff_between', 'count_entries', 'get_integrity_status'], array_column($result['tools'], 'name'), 'The Eloquent reader can count and tell the integrity.');
    }

    public function testValueSearchAndCounts(): void
    {
        $this->actingAs($this->alice);

        $found = $this->mcp($this->tool('search_entries', ['entities' => ['Post'], 'values' => [['field' => 'title', 'value' => 'Second post']]]));
        $this->assertFalse($found['isError'] ?? false);
        $this->assertSame(['insert'], array_column($found['structuredContent']['entries'], 'type'));
        $this->assertSame('Second post', $found['structuredContent']['entries'][0]['changes']['title']['new']);

        $redacted = $this->mcp($this->tool('search_entries', ['values' => [['field' => 'email', 'value' => 'bob@example.com']]]));
        $this->assertTrue($redacted['isError']);
        $this->assertStringContainsString('are redacted: they cannot be searched', (string) $redacted['content'][0]['text']);

        $count = $this->mcp($this->tool('count_entries', ['entities' => ['Post'], 'types' => ['insert'], 'byDay' => true]));
        $this->assertFalse($count['isError'] ?? false);
        $this->assertSame(2, $count['structuredContent']['entries']);
        $this->assertSame(2, $count['structuredContent']['actions'], 'The two posts are created by two transactions.');
        $this->assertSame(2, array_sum($count['structuredContent']['by_day']));
    }

    public function testTheClientReadsAsItsUser(): void
    {
        $this->actingAs($this->bob);
        $result = $this->mcp($this->tool('list_audited_entities', []));
        $this->assertSame([User::class], array_column($result['structuredContent']['entities'], 'name'), 'Post needs the "auditor" ability.');

        $denied = $this->mcp($this->tool('get_entity_history', ['entity' => 'Post', 'id' => '1']));
        $this->assertTrue($denied['isError']);

        $this->actingAs($this->alice);
        $this->assertSame([Post::class, User::class], array_column($this->mcp($this->tool('list_audited_entities', []))['structuredContent']['entities'], 'name'));

        $history = $this->mcp($this->tool('get_entity_history', ['entity' => 'User', 'id' => (string) $this->bob->id]));
        $this->assertFalse($history['isError'] ?? false);
        $entries = $history['structuredContent']['entries'];
        $this->assertCount(1, $entries);
        $this->assertSame('insert', $entries[0]['type']);
        $this->assertSame(['old' => null, 'new' => Options::REDACTED], $entries[0]['changes']['email'], 'The email field is redacted by the configuration.');
        $this->assertSame('Bob', $entries[0]['changes']['name']['new']);
        $this->assertStringNotContainsString('bob@example.com', (string) $history['content'][0]['text']);
    }

    public function testTheTextIsTheTranslatedPhraseOfTheViewer(): void
    {
        $this->app->setLocale('fr');
        $this->actingAs($this->alice);

        $history = $this->mcp($this->tool('get_entity_history', ['entity' => 'Post', 'id' => '1']));

        $this->assertMatchesRegularExpression('/^- \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC · /m', (string) $history['content'][0]['text']);
        $this->assertStringContainsString('a créé', (string) $history['content'][0]['text']);
    }

    #[DefineEnvironment('requireTheAuditorAbility')]
    public function testTheRequiredAbility(): void
    {
        $this->actingAs($this->bob);
        $this->assertForbidden($this->post('/audit/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $this->headers()));

        $this->actingAs($this->alice);
        $this->assertNotEmpty($this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['tools']);
    }

    public function testDisabledAuditor(): void
    {
        $this->app->make(Auditor::class)->getConfiguration()->disable();
        $this->actingAs($this->alice);

        $this->post('/audit/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $this->headers())->assertNotFound();
    }

    #[DefineEnvironment('enableTheViewerToo')]
    public function testTheEndpointComesBeforeTheViewerPages(): void
    {
        $this->assertSame('auditor.mcp', $this->app->make('router')->getRoutes()->match($this->app->make('request')->create('/audit/mcp', 'GET'))->getName());
    }

    protected function turnTheMcpServerOff(Application $app): void
    {
        $app['config']->set('auditor.mcp.enabled', false);
    }

    protected function limitTheViewerToADomain(Application $app): void
    {
        $app['config']->set('auditor.viewer.domain', 'admin.example.com');
    }

    protected function authenticateOnTheAdminGuard(Application $app): void
    {
        $app['config']->set('auditor.mcp.http.guard', 'admin');
    }

    protected function requireTheAuditorAbility(Application $app): void
    {
        $app['config']->set('auditor.mcp.http.required_ability', 'auditor');
    }

    protected function enableTheViewerToo(Application $app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('auditor.viewer', ['enabled' => true, 'middleware' => ['web']]);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function tool(string $name, array $arguments): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => (object) $arguments]];
    }

    /**
     * Posts a JSON-RPC message and returns the "result" of the answer.
     *
     * @param array<string, mixed> $message
     *
     * @return array<string, mixed>
     */
    private function mcp(array $message): array
    {
        $response = $this->call('POST', '/audit/mcp', [], [], [], $this->server(), json_encode($message, JSON_THROW_ON_ERROR));
        $body = (string) $response->getContent();
        $this->assertSame(200, $response->getStatusCode(), $body);

        if (str_starts_with((string) $response->headers->get('Content-Type'), 'text/event-stream')) {
            preg_match('/^data: (.+)$/m', $body, $matches);
            $body = $matches[1] ?? '';
        }

        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('result', $decoded, $body);
        $this->assertIsArray($decoded['result']);

        return $decoded['result'];
    }

    /**
     * Authenticated but not allowed: 403, without the WWW-Authenticate header that would make the client authenticate
     * again.
     */
    private function assertForbidden(TestResponse $response): void
    {
        $this->assertSame(403, $response->getStatusCode());
        $this->assertNull($response->headers->get('WWW-Authenticate'));
        $this->assertSame('Access denied.', $response->json('error.message'));
        $this->assertStringNotContainsString('list_audited_entities', (string) $response->getContent());
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return ['Accept' => 'application/json, text/event-stream', 'Mcp-Protocol-Version' => '2025-11-25'];
    }

    /**
     * @return array<string, string>
     */
    private function server(): array
    {
        return ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25'];
    }
}
