<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Viewer;

use DH\Auditor\Provider\Eloquent\EloquentProvider;
use Illuminate\Database\Connection;
use Illuminate\Support\ConfigurationUrlParser;

/**
 * Identifies the database the audit entries of a model are read from, for the keys of the viewer cache: an application
 * may switch databases (one per tenant) behind a single connection.
 */
final readonly class DatabaseIdentifier
{
    /**
     * Options of the connection that tell a server from another.
     */
    private const array OPTIONS = ['host', 'port', 'unix_socket'];

    /**
     * @param null|\Closure(string): mixed $configuration the current configuration of a connection, by name
     */
    public function __construct(
        private EloquentProvider $provider,
        private ?\Closure $configuration = null,
    ) {}

    /**
     * Not kept from one call to the next: the database may be switched in between, on the same connection (USE,
     * SET search_path) or not.
     *
     * @param list<string> $entities
     */
    public function identify(array $entities): string
    {
        $connections = [];
        foreach ($entities as $entity) {
            $connection = $this->provider->getStorageServiceForEntity($entity)->getConnection();
            $connections[spl_object_id($connection)] = $connection;
        }

        return hash('xxh128', serialize(array_map($this->describe(...), array_values($connections))));
    }

    /**
     * @return list<mixed>
     */
    private function describe(Connection $connection): array
    {
        return [
            $this->servers($connection),
            $connection->getDatabaseName(),
            $connection->getTablePrefix(),
            // the configuration does not tell everything: a statement may have switched since
            $this->currentDatabase($connection),
        ];
    }

    /**
     * The server of the connection, and those its current configuration names: DB::reconnect() gives a connection another
     * server without telling it.
     *
     * @return list<array<array-key, mixed>>
     */
    private function servers(Connection $connection): array
    {
        $configuration = $this->configuration instanceof \Closure ? ($this->configuration)((string) $connection->getName()) : null;
        $configuration = \is_array($configuration) ? new ConfigurationUrlParser()->parseConfiguration($configuration) : [];
        $write = \is_array($configuration['write'] ?? null) ? $configuration['write'] : [];

        $options = array_flip(self::OPTIONS);
        $servers = [array_intersect_key($configuration, $options)];
        if (!isset($write[0])) {
            return [...$servers, array_intersect_key($write, $options), array_map($connection->getConfig(...), self::OPTIONS)];
        }

        // several write servers, one of them drawn for each connection: the list stands for the database
        foreach ($write as $server) {
            $servers[] = \is_array($server) ? array_intersect_key($server, $options) : [];
        }

        return $servers;
    }

    /**
     * @return null|array<string, mixed>
     */
    private function currentDatabase(Connection $connection): ?array
    {
        $sql = match ($connection->getDriverName()) {
            'mysql', 'mariadb' => 'SELECT DATABASE() AS name',
            // the schemas of the search path too: one per tenant is common
            'pgsql' => "SELECT CURRENT_DATABASE() AS name, ARRAY_TO_STRING(CURRENT_SCHEMAS(false), ',') AS schemas",
            'sqlite' => "SELECT file AS name FROM pragma_database_list WHERE name = 'main'",
            // the default schema of the login too
            'sqlsrv' => 'SELECT DB_NAME() AS name, SCHEMA_NAME() AS schemas',
            default => null,
        };

        return null === $sql ? null : (array) $connection->selectOne($sql);
    }
}
