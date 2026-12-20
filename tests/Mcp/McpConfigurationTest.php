<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Mcp;

use DH\Auditor\Mcp\Options;
use DH\Auditor\Mcp\Tool\AuditTools;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Http\Controllers\McpController;
use DH\AuditorLaravel\Http\Middleware\EnsureAuditorIsEnabled;
use DH\AuditorLaravel\Mcp\PhraserHistoryDescriber;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The "mcp" options, as auditor-bundle's McpConfigurationTest.
 *
 * @internal
 */
#[CoversClass(AuditorServiceProvider::class)]
final class McpConfigurationTest extends TestCase
{
    public function testDisabledByDefault(): void
    {
        $config = AuditorServiceProvider::mcpOptions($this->app->make('config')->get('auditor.mcp'));
        $this->assertFalse($config['enabled']);
        $this->assertFalse($config['http']['enabled']);
        $this->assertSame(['api'], $config['http']['middleware']);
        $this->assertSame('sanctum', $config['http']['guard']);
        $this->assertNull($config['http']['required_ability']);
        $this->assertNull($config['log_channel']);
        $this->assertSame([
            'default_limit' => 20,
            'max_limit' => 100,
            'max_diff_entries' => 500,
            'max_value_length' => 500,
            'expose_ip' => false,
            'expose_username' => true,
            'expose_extra_data' => false,
            'redacted_fields' => [],
            'value_search' => true,
            'integrity_status' => true,
        ], $config['options'], 'The defaults of the published config are those of DH\Auditor\Mcp\Options.');

        $defaults = new Options();
        $this->assertSame($defaults->defaultLimit, $config['options']['default_limit']);
        $this->assertSame($defaults->maxLimit, $config['options']['max_limit']);
        $this->assertSame($defaults->maxDiffEntries, $config['options']['max_diff_entries']);
        $this->assertSame($defaults->maxValueLength, $config['options']['max_value_length']);
        $this->assertSame($defaults->exposeIp, $config['options']['expose_ip']);
        $this->assertSame($defaults->exposeUsername, $config['options']['expose_username']);
        $this->assertSame($defaults->exposeExtraData, $config['options']['expose_extra_data']);
        $this->assertSame($defaults->valueSearch, $config['options']['value_search']);
        $this->assertSame($defaults->integrityStatus, $config['options']['integrity_status']);

        $this->assertArrayNotHasKey('audit:mcp', $this->app->make(Kernel::class)->all());
        $this->assertFalse($this->app->make('router')->getRoutes()->hasNamedRoute('auditor.mcp'));
    }

    #[DefineEnvironment('enableTheServer')]
    public function testEnabled(): void
    {
        $options = $this->app->make(Options::class);
        $this->assertSame(10, $options->defaultLimit);
        $this->assertSame(50, $options->maxLimit);
        $this->assertSame(500, $options->maxDiffEntries);
        $this->assertSame(0, $options->maxValueLength);
        $this->assertTrue($options->exposeIp);
        $this->assertFalse($options->exposeUsername);
        $this->assertFalse($options->exposeExtraData);
        $this->assertSame(['email', Post::class.'::body'], $options->redactedFields);
        $this->assertFalse($options->valueSearch);
        $this->assertFalse($options->integrityStatus);

        $this->assertInstanceOf(AuditTools::class, $this->app->make(AuditTools::class));
        $this->assertInstanceOf(PhraserHistoryDescriber::class, $this->app->make(PhraserHistoryDescriber::class));
        $this->assertArrayHasKey('audit:mcp', $this->app->make(Kernel::class)->all());
        $this->assertFalse($this->app->make('router')->getRoutes()->hasNamedRoute('auditor.mcp'), 'The HTTP endpoint is off unless enabled.');
    }

    #[DefineEnvironment('enableTheEndpoint')]
    public function testHttp(): void
    {
        $route = $this->app->make('router')->getRoutes()->getByName('auditor.mcp');
        $this->assertNotNull($route);
        $this->assertSame('backoffice/mcp', $route->uri());
        $this->assertSame(['GET', 'POST', 'DELETE'], array_values(array_diff($route->methods(), ['HEAD'])));
        $this->assertSame([EnsureAuditorIsEnabled::class, 'api', 'auth:api'], $route->middleware());
        $this->assertInstanceOf(McpController::class, $this->app->make(McpController::class));
    }

    /**
     * @param array<string, mixed> $mcp
     */
    #[DataProvider('provideEnvironmentValuesCases')]
    public function testEnvironmentValues(array $mcp, string $key, mixed $expected): void
    {
        $this->assertSame($expected, AuditorServiceProvider::mcpOptions($mcp)['options'][$key]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, mixed}>
     */
    public static function provideEnvironmentValuesCases(): iterable
    {
        yield 'digits' => [['max_limit' => ' 50 '], 'max_limit', 50];

        yield 'zero length' => [['max_value_length' => '0'], 'max_value_length', 0];

        yield 'null keeps the default' => [['default_limit' => null], 'default_limit', 20];

        yield 'on' => [['expose_ip' => 'on'], 'expose_ip', true];

        yield 'off' => [['expose_username' => 'off'], 'expose_username', false];

        yield '0' => [['value_search' => '0'], 'value_search', false];

        yield '1' => [['expose_extra_data' => 1], 'expose_extra_data', true];

        yield 'list' => [['redacted_fields' => ['a' => 'email']], 'redacted_fields', ['email']];
    }

    public function testSwitches(): void
    {
        $this->assertTrue(AuditorServiceProvider::mcpOptions(true)['enabled']);
        $this->assertTrue(AuditorServiceProvider::mcpOptions(['enabled' => '1', 'http' => 'on'])['http']['enabled']);
        $this->assertFalse(AuditorServiceProvider::mcpOptions(['enabled' => 'nope'])['enabled'], 'An unreadable switch keeps the server off.');
        $this->assertNull(AuditorServiceProvider::mcpOptions(['http' => ['required_ability' => '']])['http']['required_ability']);
        $this->assertNull(AuditorServiceProvider::mcpOptions(['log_channel' => ''])['log_channel']);
        $this->assertSame('mcp', AuditorServiceProvider::mcpOptions(['log_channel' => 'mcp'])['log_channel']);
        $this->assertNull(AuditorServiceProvider::mcpOptions(['http' => ['guard' => null]])['http']['guard'], 'null: the default guard.');
        $this->assertNull(AuditorServiceProvider::mcpOptions(['http' => ['guard' => '']])['http']['guard']);
    }

    /**
     * @param array<string, mixed> $mcp
     */
    #[DataProvider('provideInvalidOptionsCases')]
    public function testInvalidOptions(array $mcp, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        AuditorServiceProvider::mcpOptions($mcp);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideInvalidOptionsCases(): iterable
    {
        yield 'zero limit' => [['default_limit' => 0], '"auditor.mcp.default_limit" option must be an integer greater than or equal to 1'];

        yield 'negative length' => [['max_value_length' => -1], '"auditor.mcp.max_value_length" option must be an integer greater than or equal to 0'];

        yield 'not a number' => [['max_diff_entries' => '5O0'], '"auditor.mcp.max_diff_entries" option must be an integer'];

        yield 'float' => [['max_limit' => 1.5], '"auditor.mcp.max_limit" option must be an integer'];

        yield 'max below default' => [['default_limit' => 50, 'max_limit' => 10], '"auditor.mcp.max_limit" option (10) must be at least the "auditor.mcp.default_limit" option (50)'];

        yield 'unreadable privacy switch' => [['expose_ip' => 'maybe'], '"auditor.mcp.expose_ip" option must be a boolean'];

        yield 'array switch' => [['value_search' => []], '"auditor.mcp.value_search" option must be a boolean'];

        yield 'redacted string' => [['redacted_fields' => 'email'], '"auditor.mcp.redacted_fields" option must be a list of field names'];

        yield 'redacted empty' => [['redacted_fields' => ['']], '"auditor.mcp.redacted_fields" option must be a list of field names'];

        yield 'middleware string' => [['http' => ['middleware' => 'api']], '"auditor.mcp.http.middleware" option must be a list of middleware'];

        yield 'middleware not a name' => [['http' => ['middleware' => ['api', 42]]], '"auditor.mcp.http.middleware" option must be a list of middleware'];

        yield 'guard' => [['http' => ['guard' => false]], '"auditor.mcp.http.guard" option must be the name of a guard'];

        yield 'ability' => [['http' => ['required_ability' => ['auditor']]], '"auditor.mcp.http.required_ability" option must be the name of a Gate ability'];

        yield 'channel' => [['log_channel' => false], '"auditor.mcp.log_channel" option must be the name of a log channel'];
    }

    protected function enableTheServer(Application $app): void
    {
        $app['config']->set('auditor.mcp', [
            'enabled' => true,
            'default_limit' => 10,
            'max_limit' => '50',
            'max_value_length' => 0,
            'expose_ip' => 'true',
            'expose_username' => false,
            'redacted_fields' => ['email', Post::class.'::body'],
            'value_search' => false,
            'integrity_status' => 'off',
        ]);
    }

    protected function enableTheEndpoint(Application $app): void
    {
        $app['config']->set('auditor.viewer.prefix', 'backoffice');
        $app['config']->set('auditor.mcp', ['enabled' => true, 'http' => ['enabled' => true, 'middleware' => ['api', 'auth:api']]]);
    }
}
