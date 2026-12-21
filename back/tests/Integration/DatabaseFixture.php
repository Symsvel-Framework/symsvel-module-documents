<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261202120000;
use DoctrineMigrations\Version20261202140000;
use DoctrineMigrations\Version20261215070000;
use Psr\Log\NullLogger;

/** Only test-owned SQLite or explicitly dedicated, local CI databases. */
final class DatabaseFixture
{
    /** A file-backed SQLite database is needed only for process-crash tests. */
    public static function connect(?string $sqlitePath = null): Connection
    {
        $engine = getenv('SYMSVEL_DOCUMENTS_TEST_ENGINE') ?: 'sqlite';
        if ('sqlite' === $engine) {
            $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite'] + (
                null === $sqlitePath ? ['memory' => true] : ['path' => $sqlitePath]
            ));
        } else {
            if ('true' !== getenv('CI') || 'true' !== getenv('GITHUB_ACTIONS')) {
                throw new \RuntimeException('External database fixtures are reserved for isolated GitHub CI.');
            }
            $password = getenv('SYMSVEL_DOCUMENTS_TEST_PASSWORD');
            if (false === $password || '' === $password) {
                throw new \RuntimeException('Missing dedicated CI database password.');
            }
            $params = match ($engine) {
                'postgres' => ['driver' => 'pdo_pgsql', 'port' => 5432, 'user' => 'symsvel_ci'],
                'mysql' => ['driver' => 'pdo_mysql', 'port' => 3306, 'user' => 'symsvel_ci', 'charset' => 'utf8mb4'],
                'mariadb' => ['driver' => 'pdo_mysql', 'port' => 3307, 'user' => 'symsvel_ci', 'charset' => 'utf8mb4'],
                default => throw new \RuntimeException('Unsupported CI database engine.'),
            };
            $connection = DriverManager::getConnection($params + [
                'host' => '127.0.0.1',
                'dbname' => 'symsvel_documents_ci',
                'password' => $password,
            ]);
        }

        // Never drop or reuse a pre-existing schema.
        if ([] !== $connection->createSchemaManager()->listTableNames()) {
            $connection->close();
            throw new \RuntimeException('The dedicated database fixture must be empty.');
        }
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $connection->executeStatement('PRAGMA foreign_keys = ON');
        }

        return $connection;
    }

    public static function migrate(Connection $connection): void
    {
        require_once dirname(__DIR__, 3).'/Migration/Version20261202120000.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261202140000.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261215070000.php';
        $schema = new Schema();
        (new Version20261202120000($connection, new NullLogger()))->up($schema);
        (new Version20261202140000($connection, new NullLogger()))->up($schema);
        (new Version20261215070000($connection, new NullLogger()))->up($schema);
        foreach ($schema->toSql($connection->getDatabasePlatform()) as $sql) {
            $connection->executeStatement($sql);
        }
    }

    public static function close(Connection $connection): void
    {
        try {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $schema = $connection->createSchemaManager();
            // The test-owned relation must be dropped before the document table.
            if ($schema->tablesExist(['example_relation'])) {
                $schema->dropTable('example_relation');
            }
            foreach (['symsvel_image_public_projections', 'symsvel_image_generation_slots', 'symsvel_image_generations', 'symsvel_document_deletions', 'symsvel_documents'] as $table) {
                if ($schema->tablesExist([$table])) {
                    $schema->dropTable($table);
                }
            }
        } finally {
            $connection->close();
        }
    }
}
