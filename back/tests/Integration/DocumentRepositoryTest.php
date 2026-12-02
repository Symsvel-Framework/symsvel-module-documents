<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261202120000;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Persistence\DocumentRepository;

final class DocumentRepositoryTest extends TestCase
{
    private Connection $connection;
    private DocumentRepository $repository;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3).'/Migration/Version20261202120000.php';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $migration = new Version20261202120000($this->connection, new NullLogger());
        $schema = new Schema();
        $migration->up($schema);
        foreach ($schema->toSql($this->connection->getDatabasePlatform()) as $sql) {
            $this->connection->executeStatement($sql);
        }
        $this->repository = new DocumentRepository($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testRoundTripAndDeletion(): void
    {
        $document = $this->document();
        self::assertNull($this->repository->find($document->id));
        $this->repository->insert($document);
        self::assertEquals($document, $this->repository->find($document->id));
        self::assertTrue($this->repository->delete($document->id));
        self::assertNull($this->repository->find($document->id));
        self::assertFalse($this->repository->delete($document->id));
    }

    public function testStorageKeyUniqueWithinVisibility(): void
    {
        $this->repository->insert($this->document());
        $public = $this->document('b', DocumentVisibility::PUBLIC);
        $this->repository->insert($public);
        self::assertEquals($public, $this->repository->find($public->id));
        $this->expectException(UniqueConstraintViolationException::class);
        $this->repository->insert($this->document('c'));
    }

    public function testRejectsCorruptVisibilityAndIdentity(): void
    {
        $document = $this->document();
        $this->repository->insert($document);
        foreach ([
            ['visibility' => 'system'],
            ['visibility' => 'private', 'storage_identity' => str_repeat('0', 64)],
        ] as $changes) {
            $this->connection->update('symsvel_documents', $changes, ['id' => $document->id]);
            try {
                $this->repository->find($document->id);
                self::fail('Expected corrupt metadata rejection.');
            } catch (\UnexpectedValueException $exception) {
                self::assertSame('documents.metadata.corrupt', $exception->getMessage());
            }
        }
    }

    #[DataProvider('platforms')]
    public function testMigrationCompilesPortableSchema(AbstractPlatform $platform): void
    {
        $migration = new Version20261202120000($this->connection, new NullLogger());
        $schema = new Schema();
        $migration->up($schema);
        self::assertTrue($schema->hasTable('symsvel_documents'));
        self::assertNotEmpty($schema->toSql($platform));
        self::assertTrue($schema->getTable('symsvel_documents')->hasIndex('uniq_symsvel_documents_storage'));
        $migration->down($schema);
        self::assertFalse($schema->hasTable('symsvel_documents'));
    }

    public static function platforms(): iterable
    {
        yield 'sqlite' => [new SQLitePlatform()];
        yield 'postgresql' => [new PostgreSQLPlatform()];
        yield 'mysql' => [new MySQLPlatform()];
        yield 'mariadb' => [new MariaDBPlatform()];
    }

    private function document(string $id = 'a', DocumentVisibility $visibility = DocumentVisibility::PRIVATE): Document
    {
        return new Document(str_repeat($id, 32), 'Justificatif.pdf', 'dossiers/142/a.pdf', 'application/pdf', 5000000000, str_repeat('a', 64), $visibility, new \DateTimeImmutable('2026-12-02T12:00:00+01:00'));
    }
}
