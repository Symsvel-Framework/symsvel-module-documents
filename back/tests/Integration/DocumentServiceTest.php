<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261202120000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use SymSvel\Module\Documents\DocumentCreationException;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageOperatorInterface;
use SymSvel\Module\Documents\Storage\StorageSpace;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;
use SymSvel\Module\Documents\Storage\StorageWriteResult;
use SymSvel\Module\Documents\UploadPolicy;

final class DocumentServiceTest extends TestCase
{
    private Connection $connection;
    private DocumentRepository $repository;
    private LocalStorageOperator $storage;
    private string $root;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3).'/Migration/Version20261202120000.php';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        (new Version20261202120000($this->connection, new NullLogger()))->up($schema);
        foreach ($schema->toSql($this->connection->getDatabasePlatform()) as $sql) {
            $this->connection->executeStatement($sql);
        }
        $this->repository = new DocumentRepository($this->connection);
        $this->root = sys_get_temp_dir().'/symsvel-documents-service-'.bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
        $this->storage = new LocalStorageOperator($this->root);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testGeneratedPrivateDocumentAndPublicUrlRestriction(): void
    {
        $service = $this->service();
        $source = $this->source();
        try {
            $document = $service->store($source, 'notes.txt', DocumentVisibility::PRIVATE, $this->policy(), 'dossiers/{id}', ['id' => 42]);
            self::assertTrue(is_resource($source));
            self::assertSame('dossiers/42/'.$document->id.'.txt', $document->storageKey);
            self::assertEquals($document, $service->find($document->id));
            $stream = $service->openRead($document->id);
            try {
                self::assertSame('Example text.', stream_get_contents($stream));
            } finally {
                fclose($stream);
            }
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('documents.lifecycle.not_public');
            $service->publicUrl($document->id);
        } finally {
            fclose($source);
        }
    }

    public function testPublicUploadUsesCanonicalExtensionAndUrl(): void
    {
        $file = tempnam($this->root, 'upload-');
        file_put_contents($file, 'Example text.');
        $document = $this->service()->upload(new UploadedFile($file, 'client.php', 'image/png', UPLOAD_ERR_OK, true), DocumentVisibility::PUBLIC, $this->policy());
        self::assertSame('client.php', $document->originalName);
        self::assertSame($document->id.'.txt', $document->storageKey);
        self::assertSame('https://cdn.example.test/'.$document->storageKey, $this->service()->publicUrl($document->id));
    }

    public function testDangerousPublicExtensionRejectedBeforeReservation(): void
    {
        $source = $this->source();
        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('documents.lifecycle.unsafe_public_type');
            $this->service()->store($source, 'file.txt', DocumentVisibility::PUBLIC, new UploadPolicy(1024, ['text/plain' => 'php']));
        } finally {
            fclose($source);
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_documents'));
        }
    }

    public function testActiveTransactionRejectedBeforeStorage(): void
    {
        $this->connection->beginTransaction();
        $source = $this->source();
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('documents.lifecycle.active_transaction');
            $this->service()->store($source, 'file.txt', DocumentVisibility::PRIVATE, $this->policy());
        } finally {
            fclose($source);
            $this->connection->rollBack();
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_documents'));
        }
    }

    public function testAmbiguousStorageFailureLeavesHiddenReservation(): void
    {
        $storage = new class($this->storage) implements StorageOperatorInterface {
            public function __construct(private LocalStorageOperator $inner) {}
            public function write(StorageSpace $space, string $key, mixed $source): StorageWriteResult
            {
                $this->inner->write($space, $key, $source);
                throw new \RuntimeException('Simulated failure after publication');
            }
            public function openRead(StorageSpace $space, string $key): mixed { return $this->inner->openRead($space, $key); }
            public function exists(StorageSpace $space, string $key): bool { return $this->inner->exists($space, $key); }
            public function delete(StorageSpace $space, string $key): bool { return $this->inner->delete($space, $key); }
        };
        $source = $this->source();
        try {
            $this->service($storage)->store($source, 'file.txt', DocumentVisibility::PRIVATE, $this->policy());
            self::fail('Expected creation failure.');
        } catch (DocumentCreationException $exception) {
            $row = $this->connection->fetchAssociative('SELECT * FROM symsvel_documents WHERE id = ?', [$exception->documentId]);
            self::assertIsArray($row);
            self::assertSame('pending', $row['state']);
            self::assertNull($this->service()->find($exception->documentId));
            self::assertTrue($this->storage->exists(StorageSpace::PRIVATE, $row['storage_key']));
            self::assertInstanceOf(\RuntimeException::class, $exception->getPrevious());
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('documents.lifecycle.not_found');
            $this->service()->openRead($exception->documentId);
        } finally {
            fclose($source);
        }
    }

    private function service(?StorageOperatorInterface $storage = null): DocumentService
    {
        return new DocumentService($this->repository, $storage ?? $this->storage, new StorageUrlResolver('https://cdn.example.test'));
    }

    private function policy(): UploadPolicy
    {
        return new UploadPolicy(1024, ['text/plain' => 'txt']);
    }

    /** @return resource */
    private function source(): mixed
    {
        $source = fopen('php://temp', 'w+b');
        fwrite($source, 'Example text.');
        rewind($source);

        return $source;
    }
}
