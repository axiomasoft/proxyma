<?php

declare(strict_types=1);

namespace Proxyma\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Packman\Attributes\Api;
use PDO;

/** Opt-in for a host that runs the schema set inside its own PostgreSQL migration transaction. */
#[Api(since: '1.0')]
final readonly class HostMigrationTransaction
{
    public function __construct(private string $connectionName, private string $schema) {}

    public function connection(DatabaseManager $manager): Connection
    {
        $connection = $manager->getConnections()[$this->connectionName] ?? null;
        if ($manager->getDefaultConnection() !== $this->connectionName || ! $connection instanceof Connection
            || $connection->getName() !== $this->connectionName || $connection->getDriverName() !== 'pgsql'
            || $connection->transactionLevel() < 1) {
            throw new LogicException('Proxyma requires the active host migration connection.');
        }
        $pdo = $connection->getRawPdo();
        if (! $pdo instanceof PDO || ! $pdo->inTransaction()) {
            throw new LogicException('Proxyma requires an open host transaction in the declared schema.');
        }
        $schema = $pdo->query('SELECT pg_catalog.current_schema()');
        if ($schema === false || $schema->fetchColumn() !== $this->schema) {
            throw new LogicException('Proxyma requires an open host transaction in the declared schema.');
        }

        return $connection;
    }
}
