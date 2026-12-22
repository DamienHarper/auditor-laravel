<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Viewer;

use DH\Auditor\Provider\Eloquent\EloquentProvider;
use Illuminate\Database\Connection;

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

    public function __construct(private EloquentProvider $provider) {}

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
            array_map($connection->getConfig(...), self::OPTIONS),
            $connection->getDatabaseName(),
            $connection->getTablePrefix(),
            // the configuration does not tell everything: a statement may have switched since
            $this->currentDatabase($connection),
        ];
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
            'sqlsrv' => 'SELECT DB_NAME() AS name',
            default => null,
        };

        return null === $sql ? null : (array) $connection->selectOne($sql);
    }
}
