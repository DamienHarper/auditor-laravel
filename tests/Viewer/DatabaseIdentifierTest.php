<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Viewer;

use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use DH\AuditorLaravel\Viewer\ActivityGraphProvider;
use DH\AuditorLaravel\Viewer\DatabaseIdentifier;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\SQLiteConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(DatabaseIdentifier::class)]
final class DatabaseIdentifierTest extends TestCase
{
    private const string ENTITY = 'App\Models\Post';

    /**
     * @var list<string>
     */
    private array $files = [];

    protected function tearDown(): void
    {
        \array_map(unlink(...), array_filter($this->files, is_file(...)));
        parent::tearDown();
    }

    public function testTheCachedValuesOfADatabaseAreNotReadInAnother(): void
    {
        $first = $this->file();
        $second = $this->file();
        $connection = $this->sqlite($first);
        $cache = new ActivityGraphProvider(7, 'bottom', 300, new Repository(new ArrayStore()), true, new DatabaseIdentifier($this->provider($connection)));

        $read = static fn (int $tenant): array => [
            $cache->getActionCount(self::ENTITY, static fn (): int => $tenant),
            $cache->getFilteredActionCount(self::ENTITY, ['type' => 'update'], static fn (): int => $tenant),
            $cache->getFilterOptions(self::ENTITY, static fn (): array => ['users' => [$tenant]]),
            $cache->rememberPerDatabase('dh_auditor.authors.', self::ENTITY.'#1#1', [self::ENTITY], static fn (): string => 'user '.$tenant),
        ];
        $expected = static fn (int $tenant): array => [$tenant, $tenant, ['users' => [$tenant]], 'user '.$tenant];

        $this->assertSame($expected(1), $read(1));
        $this->assertSame($expected(1), $read(-1), 'Read from the cache.');

        $this->switchTo($connection, $second);
        $this->assertSame($expected(2), $read(2), 'Another database behind the same connection.');
        $this->assertSame($expected(2), $read(-1), 'It has its own cached values.');

        $this->switchTo($connection, $first);
        $this->assertSame($expected(1), $read(-1), 'The first one keeps its own.');

        $this->assertTrue($cache->clearCache(self::ENTITY));
        $this->assertSame($expected(3), $read(3), 'Cleared.');
        $this->switchTo($connection, $second);
        $this->assertSame($expected(4), $read(4), 'In every database: the console is not connected to that of a tenant.');
    }

    public function testTheConfigurationTellsTheServersApart(): void
    {
        $config = ['driver' => 'mysql', 'host' => 'one', 'port' => 3_306, 'username' => 'app', 'password' => 'secret'];
        $identify = fn (array $config, string $database = 'app', string $prefix = ''): string => $this->identify($this->connection($config, $database, $prefix));

        $this->assertSame($identify($config), $identify(['username' => 'other', 'password' => 'other'] + $config), 'Credentials may rotate.');
        $this->assertNotSame($identify($config), $identify(['host' => 'two'] + $config));
        $this->assertNotSame($identify($config), $identify(['port' => 3_307] + $config));
        $this->assertNotSame($identify($config), $identify($config, 'other'));
        $this->assertNotSame($identify($config), $identify($config, 'app', 'tenant_'));
    }

    public function testTheCurrentConfigurationTellsTheServersApart(): void
    {
        $identify = function (array $current, string $host = 'one'): string {
            $connection = $this->connection(['driver' => 'mysql', 'host' => $host], 'app', '');
            $connection->method('getName')->willReturn('tenant');

            return new DatabaseIdentifier($this->provider($connection), static fn (string $name): ?array => 'tenant' === $name ? $current : null)->identify([self::ENTITY]);
        };

        // DB::reconnect() only replaces the PDO: the connection still names its first server
        $this->assertNotSame($identify(['host' => 'one']), $identify(['host' => 'two']));
        $this->assertNotSame($identify(['url' => 'mysql://app:secret@one/app']), $identify(['url' => 'mysql://app:secret@two/app']));
        $this->assertSame($identify(['url' => 'mysql://app:secret@one/app']), $identify(['url' => 'mysql://app:other@one/app']), 'Credentials may rotate.');
        $this->assertNotSame($identify(['write' => ['host' => 'one']]), $identify(['write' => ['host' => 'two']]));
        $this->assertNotSame($identify(['host' => 'one'], 'one'), $identify(['host' => 'one'], 'two'), 'Configured, not reconnected yet.');

        // one of several write servers is drawn for each connection
        $servers = ['write' => [['host' => 'one'], ['host' => 'two']]];
        $this->assertSame($identify($servers, 'one'), $identify($servers, 'two'));
        $this->assertNotSame($identify($servers), $identify(['write' => [['host' => 'one'], ['host' => 'three']]]));
        $this->assertNotSame($identify($servers), $identify($servers, 'other'), 'Connected elsewhere under the same name (DB::connectUsing()).');
        $ports = ['port' => 3_306] + $servers;
        $this->assertNotSame($identify($ports), $identify(['port' => 3_307] + $ports), 'The common options hold for each of them.');
    }

    /**
     * @param array<string, string> $first
     * @param array<string, string> $second
     */
    #[DataProvider('provideTheDatabaseIsAskedForItsNameCases')]
    public function testTheDatabaseIsAskedForItsName(string $driver, array $first, array $second): void
    {
        $config = ['driver' => $driver, 'host' => 'localhost'];
        $identifier = $this->identify($this->connection($config, 'app', '', $first));

        $this->assertSame($identifier, $this->identify($this->connection($config, 'app', '', $first)));
        $this->assertNotSame($identifier, $this->identify($this->connection($config, 'app', '', $second)), 'Switched by a statement, unseen by the configuration.');
    }

    /**
     * @return iterable<string, array{string, array<string, string>, array<string, string>}>
     */
    public static function provideTheDatabaseIsAskedForItsNameCases(): iterable
    {
        yield 'MySQL, USE' => ['mysql', ['name' => 'tenant_1'], ['name' => 'tenant_2']];

        yield 'MariaDB, USE' => ['mariadb', ['name' => 'tenant_1'], ['name' => 'tenant_2']];

        yield 'SQL Server, default schema of the login' => ['sqlsrv', ['name' => 'app', 'schemas' => 'tenant_1'], ['name' => 'app', 'schemas' => 'tenant_2']];

        yield 'PostgreSQL, SET search_path' => ['pgsql', ['name' => 'app', 'schemas' => 'tenant_1,public'], ['name' => 'app', 'schemas' => 'tenant_2,public']];
    }

    public function testTheDatabaseIsNotAskedWithoutCache(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method($this->anything());
        $cache = new ActivityGraphProvider(7, 'bottom', 300, null, true, new DatabaseIdentifier($this->provider($connection)));

        $this->assertSame(1, $cache->getActionCount(self::ENTITY, static fn (): int => 1));
        $this->assertSame(2, $cache->getActionCount(self::ENTITY, static fn (): int => 2));
    }

    public function testEveryDatabaseOfTheEntitiesCounts(): void
    {
        $connections = ['post' => $this->sqlite($this->file()), 'comment' => $this->sqlite($this->file())];
        $provider = new EloquentProvider(new Configuration(['storage_mapper' => static fn (string $entity, array $services): StorageService => $services[$entity]]));
        foreach ($connections as $name => $connection) {
            $provider->registerStorageService(new StorageService($name, $connection));
        }

        $identifier = new DatabaseIdentifier($provider);
        $post = $identifier->identify(['post']);
        $both = $identifier->identify(['post', 'comment']);
        $this->assertNotSame($post, $both);

        $this->switchTo($connections['comment'], $this->file());
        $this->assertSame($post, $identifier->identify(['post']));
        $this->assertNotSame($both, $identifier->identify(['post', 'comment']), 'The attached models are stored in another database.');
    }

    private function identify(Connection $connection): string
    {
        return new DatabaseIdentifier($this->provider($connection))->identify([self::ENTITY]);
    }

    private function provider(Connection $connection): EloquentProvider
    {
        $provider = new EloquentProvider(new Configuration([]));
        $provider->registerStorageService(new StorageService('default', $connection));

        return $provider;
    }

    /**
     * @param array<string, mixed>       $config
     * @param null|array<string, string> $row    what the server answers
     */
    private function connection(array $config, string $database, string $prefix, ?array $row = null): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getConfig')->willReturnCallback(static fn (string $option): mixed => $config[$option] ?? null);
        $connection->method('getDriverName')->willReturn($config['driver']);
        $connection->method('getDatabaseName')->willReturn($database);
        $connection->method('getTablePrefix')->willReturn($prefix);
        $connection->method('selectOne')->willReturn(null === $row ? null : (object) $row);

        return $connection;
    }

    private function sqlite(string $file): SQLiteConnection
    {
        return new SQLiteConnection(new \PDO('sqlite:'.$file), 'app', '', ['driver' => 'sqlite']);
    }

    /**
     * The same connection object on another file, unseen by its configuration.
     */
    private function switchTo(Connection $connection, string $file): void
    {
        $connection->setPdo(new \PDO('sqlite:'.$file));
    }

    private function file(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'dh_auditor_');
        $this->assertIsString($file);

        return $this->files[] = $file;
    }
}
