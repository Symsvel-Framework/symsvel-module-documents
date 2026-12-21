<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261202120000;
use DoctrineMigrations\Version20261202140000;
use DoctrineMigrations\Version20261215070000;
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
        $this->connection = DatabaseFixture::connect();
        DatabaseFixture::migrate($this->connection);
        $this->repository = new DocumentRepository($this->connection);
    }

    protected function tearDown(): void
    {
        DatabaseFixture::close($this->connection);
    }

    public function testActualMigrationDownAndUp(): void
    {
        $manager = $this->connection->createSchemaManager();
        $schema = $manager->introspectSchema();
        $target = clone $schema;
        (new Version20261215070000($this->connection, new NullLogger()))->down($target);
        (new Version20261202140000($this->connection, new NullLogger()))->down($target);
        (new Version20261202120000($this->connection, new NullLogger()))->down($target);
        foreach ($this->connection->getDatabasePlatform()->getAlterSchemaSQL($manager->createComparator()->compareSchemas($schema, $target)) as $sql) {
            $this->connection->executeStatement($sql);
        }
        self::assertSame([], $manager->listTableNames());
        DatabaseFixture::migrate($this->connection);
        self::assertTrue($manager->tablesExist(['symsvel_documents', 'symsvel_document_deletions']));
        $this->repository->insert($this->document());
        self::assertNotNull($this->repository->find(str_repeat('a', 32)));
    }

    public function testRoundTripAndDeletion(): void
    {
        $document = $this->document();
        self::assertNull($this->repository->find($document->id));
        $this->repository->insert($document);
        self::assertEquals($document, $this->repository->find($document->id));
        self::assertEquals($document, $this->repository->requestDeletion($document->id));
        self::assertNull($this->repository->find($document->id));
        $this->repository->completeDeletion($document);
        self::assertNull($this->repository->requestDeletion($document->id));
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
        $deletions = new Version20261202140000($this->connection, new NullLogger());
        $deletions->up($schema);
        self::assertTrue($schema->hasTable('symsvel_document_deletions'));
        $generations = new Version20261215070000($this->connection, new NullLogger());
        $generations->up($schema);
        self::assertTrue($schema->hasTable('symsvel_image_generations'));
        self::assertTrue($schema->hasTable('symsvel_image_generation_slots'));
        self::assertTrue($schema->getTable('symsvel_image_generations')->hasColumn('image_usage'));
        self::assertTrue($schema->hasTable('symsvel_image_public_projections'));
        foreach (['symsvel_image_generations','symsvel_image_generation_slots','symsvel_image_public_projections'] as $name) {
            foreach ($schema->getTable($name)->getColumns() as $column) {
                self::assertFalse(
                    $platform->getReservedKeywordsList()->isKeyword($column->getName()),
                    $platform::class.': '.$name.'.'.$column->getName(),
                );
            }
        }
        self::assertNotEmpty($schema->toSql($platform));
        $generations->down($schema);
        $deletions->down($schema);
        self::assertFalse($schema->hasTable('symsvel_document_deletions'));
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
