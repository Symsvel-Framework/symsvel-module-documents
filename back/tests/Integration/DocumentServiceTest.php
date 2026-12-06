<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use SymSvel\Module\Documents\DocumentCreationException;
use SymSvel\Module\Documents\DocumentDeletionException;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Http\DocumentResponseFactory;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Recovery\RecoveryStatus;
use SymSvel\Module\Documents\Document;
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
        $this->connection = DatabaseFixture::connect();
        DatabaseFixture::migrate($this->connection);
        $this->repository = new DocumentRepository($this->connection);
        $this->root = sys_get_temp_dir().'/symsvel-documents-service-'.bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
        $this->storage = new LocalStorageOperator($this->root);
    }

    protected function tearDown(): void
    {
        DatabaseFixture::close($this->connection);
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

    public function testCopyPreservesVisibilityAndBytesAndUsesIndependentKey(): void
    {
        $source = $this->source();
        try {
            $original = $this->service()->store($source, 'notes.txt', DocumentVisibility::PRIVATE, $this->policy());
        } finally {
            fclose($source);
        }
        $copy = $this->service()->copy($original->id, $this->policy(), 'archive/{year}', ['year' => 2026]);
        self::assertNotSame($original->id, $copy->id);
        self::assertSame($original->sha256, $copy->sha256);
        self::assertSame($original->size, $copy->size);
        self::assertSame($original->visibility, $copy->visibility);
        self::assertSame('archive/2026/'.$copy->id.'.txt', $copy->storageKey);
        self::assertTrue($this->storage->exists(StorageSpace::PRIVATE, $original->storageKey));
        self::assertTrue($this->storage->exists(StorageSpace::PRIVATE, $copy->storageKey));
    }

    public function testCopyRejectsCorruptSourceBeforeReservation(): void
    {
        $source = $this->source();
        try {
            $original = $this->service()->store($source, 'notes.txt', DocumentVisibility::PRIVATE, $this->policy());
        } finally {
            fclose($source);
        }
        file_put_contents($this->root.'/private/'.$original->storageKey, 'Different text.');
        try {
            $this->service()->copy($original->id, $this->policy());
            self::fail('Expected integrity failure.');
        } catch (\RuntimeException $exception) {
            self::assertSame('documents.lifecycle.integrity', $exception->getMessage());
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_documents'));
        }
    }

    public function testDeletionRemovesFileMetadataAndIntent(): void
    {
        $source = $this->source();
        try {
            $document = $this->service()->store($source, 'notes.txt', DocumentVisibility::PRIVATE, $this->policy());
        } finally {
            fclose($source);
        }
        self::assertTrue($this->service()->delete($document->id));
        self::assertNull($this->service()->find($document->id));
        self::assertFalse($this->storage->exists(StorageSpace::PRIVATE, $document->storageKey));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_document_deletions'));
        self::assertFalse($this->service()->delete($document->id));
    }

    public function testForeignKeyRestrictionProtectsFileBeforeDeletion(): void
    {
        $this->connection->executeStatement('CREATE TABLE example_relation (document_id VARCHAR(32) NOT NULL, CONSTRAINT fk_example_document FOREIGN KEY (document_id) REFERENCES symsvel_documents(id) ON DELETE RESTRICT)');
        $source = $this->source();
        try {
            $document = $this->service()->store($source, 'notes.txt', DocumentVisibility::PRIVATE, $this->policy());
        } finally {
            fclose($source);
        }
        $this->connection->insert('example_relation', ['document_id' => $document->id]);

        try {
            $this->service()->delete($document->id);
            self::fail('Expected foreign key rejection.');
        } catch (DocumentDeletionException $exception) {
            self::assertInstanceOf(\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException::class, $exception->getPrevious());
            self::assertEquals($document, $this->service()->find($document->id));
            self::assertTrue($this->storage->exists(StorageSpace::PRIVATE, $document->storageKey));
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_document_deletions'));
        }
    }

    public function testMissingFileKeepsDeletionIntentForReconciliation(): void
    {
        $source = $this->source();
        try {
            $document = $this->service()->store($source, 'notes.txt', DocumentVisibility::PRIVATE, $this->policy());
        } finally {
            fclose($source);
        }
        self::assertTrue($this->storage->delete(StorageSpace::PRIVATE, $document->storageKey));
        try {
            $this->service()->delete($document->id);
            self::fail('Expected incomplete deletion.');
        } catch (DocumentDeletionException $exception) {
            self::assertSame($document->id, $exception->documentId);
            self::assertNull($this->service()->find($document->id));
            self::assertSame($document->storageKey, $this->connection->fetchOne('SELECT storage_key FROM symsvel_document_deletions WHERE id = ?', [$document->id]));
        }

        $this->expectException(DocumentDeletionException::class);
        $this->service()->delete($document->id);
    }

    public function testFailureBeforePhysicalPublicationRetainsReservationUntilExplicitRecovery(): void
    {
        $storage = $this->createMock(StorageOperatorInterface::class);
        $storage->expects(self::once())->method('write')->willThrowException(new \RuntimeException('Simulated failure before publication'));
        $storage->expects(self::never())->method('delete');

        $source = $this->source();
        try {
            $this->service($storage)->store($source, 'notes.txt', DocumentVisibility::PRIVATE, $this->policy());
            self::fail('Expected interrupted creation.');
        } catch (DocumentCreationException $exception) {
            $id = $exception->documentId;
            $pending = $this->repository->findPending($id);
            self::assertNotNull($pending);
            self::assertNull($this->service()->find($id));
            self::assertFalse($this->storage->exists(StorageSpace::PRIVATE, $pending->storageKey));
            // Fresh recovery object, actual repository and filesystem.
            $recovery = new DocumentRecovery($this->repository, $this->storage);
            self::assertSame([$id], $recovery->pendingIds());
            self::assertSame(RecoveryStatus::NOT_VISIBLE, $recovery->inspectCreation($id));
            self::assertNotNull($this->repository->findPending($id));
            // The test owns a known empty volume; explicit confirmation only.
            $recovery->discardConfirmedMissingCreation($id);
            self::assertSame([], $recovery->pendingIds());
            self::assertNull($this->repository->findPending($id));
        } finally {
            fclose($source);
        }
    }

    public function testAmbiguousFailureAfterPhysicalDeletionRetainsIntentUntilExplicitAcknowledgment(): void
    {
        $source = $this->source();
        try {
            $document = $this->service()->store($source, 'notes.txt', DocumentVisibility::PRIVATE, $this->policy());
            rewind($source);
            $unrelated = $this->service()->store($source, 'other.txt', DocumentVisibility::PRIVATE, $this->policy());
        } finally {
            fclose($source);
        }
        $storage = $this->createMock(StorageOperatorInterface::class);
        $storage->expects(self::once())->method('delete')
            ->with(StorageSpace::PRIVATE, $document->storageKey)
            ->willReturnCallback(function (StorageSpace $space, string $key): bool {
                self::assertTrue($this->storage->delete($space, $key));
                throw new \RuntimeException('Simulated failure after physical unlink');
            });
        try {
            $this->service($storage)->delete($document->id);
            self::fail('Expected interrupted deletion.');
        } catch (DocumentDeletionException $exception) {
            self::assertSame($document->id, $exception->documentId);
            self::assertNull($this->service()->find($document->id));
            self::assertNotNull($this->repository->findDeletion($document->id));
        }

        $recovery = new DocumentRecovery($this->repository, $this->storage);
        self::assertSame(RecoveryStatus::NOT_VISIBLE, $recovery->inspectDeletion($document->id));
        self::assertSame([$document->id], $recovery->deletionIds());
        try {
            $recovery->resumeDeletion($document->id);
            self::fail('A missing file must not automatically clear its intent.');
        } catch (\RuntimeException $exception) {
            self::assertSame('documents.lifecycle.deletion_incomplete', $exception->getMessage());
        }
        self::assertNotNull($this->repository->findDeletion($document->id));
        // Independent absence check is safe in this isolated test volume.
        self::assertFileDoesNotExist($this->root.'/private/'.$document->storageKey);
        $recovery->acknowledgeConfirmedMissingDeletion($document->id);
        self::assertSame([], $recovery->deletionIds());
        self::assertEquals($unrelated, $this->service()->find($unrelated->id));
        $stream = $this->service()->openRead($unrelated->id);
        try {
            self::assertSame('Example text.', stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testRecoveryRejectsCorruptPendingBytesOfIdenticalLength(): void
    {
        $document = $this->pendingDocument('c');
        $this->repository->reserve($document);
        $source = fopen('php://temp', 'w+b');
        $corrupt = 'Example texu.';
        self::assertSame($document->size, strlen($corrupt));
        fwrite($source, $corrupt);
        rewind($source);
        try {
            $this->storage->write(StorageSpace::PRIVATE, $document->storageKey, $source);
        } finally {
            fclose($source);
        }

        $recovery = new DocumentRecovery($this->repository, $this->storage);
        self::assertSame(RecoveryStatus::MISMATCH, $recovery->inspectCreation($document->id));
        try {
            $recovery->recoverCreation($document->id);
            self::fail('Equal length does not establish integrity.');
        } catch (\RuntimeException $exception) {
            self::assertSame('documents.lifecycle.recovery_conflict', $exception->getMessage());
        }
        self::assertNull($this->service()->find($document->id));
        self::assertNotNull($this->repository->findPending($document->id));
        self::assertSame($corrupt, file_get_contents($this->root.'/private/'.$document->storageKey));
    }

    public function testRecoveryInspectsAndPromotesOnlyMatchingPendingBytes(): void
    {
        $recovery = new DocumentRecovery($this->repository, $this->storage);
        $document = $this->pendingDocument('a');
        $other = $this->pendingDocument('b');
        $this->repository->reserve($document);
        $this->repository->reserve($other);
        self::assertSame([$document->id], $recovery->pendingIds(1));
        self::assertSame([$other->id], $recovery->pendingIds(10, $document->id));
        self::assertSame(RecoveryStatus::NOT_VISIBLE, $recovery->inspectCreation($document->id));

        $source = $this->source();
        try {
            $this->storage->write(StorageSpace::PRIVATE, $document->storageKey, $source);
        } finally {
            fclose($source);
        }
        self::assertSame(RecoveryStatus::VERIFIED, $recovery->inspectCreation($document->id));
        self::assertNull($this->service()->find($document->id));
        $recovery->recoverCreation($document->id);
        self::assertEquals($document, $this->service()->find($document->id));
        self::assertSame(RecoveryStatus::NOT_FOUND, $recovery->inspectCreation($document->id));
        $recovery->discardConfirmedMissingCreation($other->id);
        self::assertSame([], $recovery->pendingIds());
    }

    public function testRecoveryNeverPromotesOrDiscardsMismatchingBytes(): void
    {
        $recovery = new DocumentRecovery($this->repository, $this->storage);
        $document = $this->pendingDocument('a');
        $this->repository->reserve($document);
        $source = $this->source();
        try {
            $this->storage->write(StorageSpace::PRIVATE, $document->storageKey, $source);
        } finally {
            fclose($source);
        }
        file_put_contents($this->root.'/private/'.$document->storageKey, 'Different text.');
        self::assertSame(RecoveryStatus::MISMATCH, $recovery->inspectCreation($document->id));
        foreach (['recoverCreation', 'discardConfirmedMissingCreation'] as $method) {
            try {
                $recovery->$method($document->id);
                self::fail('Expected recovery conflict.');
            } catch (\RuntimeException $exception) {
                self::assertSame('documents.lifecycle.recovery_conflict', $exception->getMessage());
            }
        }
        self::assertNotNull($this->repository->findPending($document->id));
        self::assertTrue($this->storage->exists(StorageSpace::PRIVATE, $document->storageKey));
    }

    public function testDeletionRecoveryResumesAndExplicitlyAcknowledgesMissingFile(): void
    {
        $recovery = new DocumentRecovery($this->repository, $this->storage);
        $source = $this->source();
        try {
            $document = $this->service()->store($source, 'notes.txt', DocumentVisibility::PRIVATE, $this->policy());
            rewind($source);
            $other = $this->service()->store($source, 'notes.txt', DocumentVisibility::PRIVATE, $this->policy());
        } finally {
            fclose($source);
        }
        $this->repository->requestDeletion($document->id);
        $this->repository->requestDeletion($other->id);
        self::assertSame(RecoveryStatus::PRESENT, $recovery->inspectDeletion($document->id));
        self::assertCount(2, $recovery->deletionIds());
        try {
            $recovery->acknowledgeConfirmedMissingDeletion($document->id);
            self::fail('Expected recovery conflict.');
        } catch (\RuntimeException $exception) {
            self::assertSame('documents.lifecycle.recovery_conflict', $exception->getMessage());
        }
        $recovery->resumeDeletion($document->id);
        self::assertFalse($this->storage->exists(StorageSpace::PRIVATE, $document->storageKey));
        self::assertSame(RecoveryStatus::NOT_FOUND, $recovery->inspectDeletion($document->id));

        $this->storage->delete(StorageSpace::PRIVATE, $other->storageKey);
        self::assertSame(RecoveryStatus::NOT_VISIBLE, $recovery->inspectDeletion($other->id));
        try {
            $recovery->resumeDeletion($other->id);
            self::fail('Expected incomplete deletion.');
        } catch (\RuntimeException $exception) {
            self::assertSame('documents.lifecycle.deletion_incomplete', $exception->getMessage());
        }
        self::assertSame([$other->id], $recovery->deletionIds());
        $recovery->acknowledgeConfirmedMissingDeletion($other->id);
        self::assertSame([], $recovery->deletionIds());
    }

    public function testRecoveryRefusesDeletionWhenLiveMetadataConflicts(): void
    {
        $recovery = new DocumentRecovery($this->repository, $this->storage);
        $source = $this->source();
        try {
            $document = $this->service()->store($source, 'notes.txt', DocumentVisibility::PRIVATE, $this->policy());
        } finally {
            fclose($source);
        }
        $this->repository->requestDeletion($document->id);
        // Simulate conflicting restored metadata, never reuse IDs in production.
        $this->repository->insert($document);
        try {
            $recovery->resumeDeletion($document->id);
            self::fail('Expected recovery conflict.');
        } catch (\RuntimeException $exception) {
            self::assertSame('documents.lifecycle.recovery_conflict', $exception->getMessage());
        }
        self::assertTrue($this->storage->exists(StorageSpace::PRIVATE, $document->storageKey));
        self::assertNotNull($this->repository->findDeletion($document->id));
        self::assertEquals($document, $this->service()->find($document->id));
    }

    public function testExclusiveFolderInspectionCorrelatesAllDurablePhasesWithoutMutations(): void
    {
        $folder = 'operations/avatar_12';
        $id = str_repeat('a', 32);
        $document = new Document($id, 'notes.txt', $folder.'/'.$id.'.txt', 'text/plain', strlen('Example text.'), hash('sha256', 'Example text.'), DocumentVisibility::PRIVATE, new \DateTimeImmutable('2026-12-02T12:00:00Z'));
        $recovery = new DocumentRecovery($this->repository, $this->storage);
        $otherSource = $this->source();
        try {
            $other = $this->service()->store($otherSource, 'notes.txt', DocumentVisibility::PRIVATE, $this->policy(), 'operations/avatarX12');
            rewind($otherSource);
            $sibling = $this->service()->store($otherSource, 'notes.txt', DocumentVisibility::PRIVATE, $this->policy(), $folder.'3');
        } finally {
            fclose($otherSource);
        }
        self::assertNull($recovery->inspectExclusiveFolder($folder));

        $this->repository->reserve($document);
        self::assertSame(['id' => $id, 'phase' => 'pending', 'visibility' => DocumentVisibility::PRIVATE, 'status' => RecoveryStatus::NOT_VISIBLE], $recovery->inspectExclusiveFolder($folder));
        $source = $this->source();
        try {
            $this->storage->write(StorageSpace::PRIVATE, $document->storageKey, $source);
        } finally {
            fclose($source);
        }
        self::assertSame(RecoveryStatus::VERIFIED, $recovery->inspectExclusiveFolder($folder)['status']);
        self::assertNull($this->repository->find($id));

        $recovery->recoverCreation($id);
        self::assertSame(['id' => $id, 'phase' => 'ready', 'visibility' => DocumentVisibility::PRIVATE, 'status' => RecoveryStatus::VERIFIED], $recovery->inspectExclusiveFolder($folder));
        self::assertSame(RecoveryStatus::VERIFIED, $recovery->inspectReady($id));
        file_put_contents($this->root.'/private/'.$document->storageKey, 'Different tex');
        self::assertSame(RecoveryStatus::MISMATCH, $recovery->inspectExclusiveFolder($folder)['status']);
        self::assertNotNull($this->repository->find($id));
        file_put_contents($this->root.'/private/'.$document->storageKey, 'Example text.');

        $this->repository->requestDeletion($id);
        self::assertSame(['id' => $id, 'phase' => 'deletion', 'visibility' => DocumentVisibility::PRIVATE, 'status' => RecoveryStatus::PRESENT], $recovery->inspectExclusiveFolder($folder));
        $this->storage->delete(StorageSpace::PRIVATE, $document->storageKey);
        self::assertSame(RecoveryStatus::NOT_VISIBLE, $recovery->inspectExclusiveFolder($folder)['status']);
        self::assertNotNull($this->repository->findDeletion($id));
        $recovery->acknowledgeConfirmedMissingDeletion($id);
        self::assertNull($recovery->inspectExclusiveFolder($folder));
        self::assertSame(RecoveryStatus::NOT_FOUND, $recovery->inspectReady($id));
        self::assertNotNull($this->repository->find($other->id));
        self::assertNotNull($this->repository->find($sibling->id));
    }

    public function testExclusiveFolderInspectionRefusesAmbiguousMetadata(): void
    {
        $recovery = new DocumentRecovery($this->repository, $this->storage);
        $source = $this->source();
        try {
            $first = $this->service()->store($source, 'notes.txt', DocumentVisibility::PRIVATE, $this->policy(), 'operations/a');
            rewind($source);
            $second = $this->service()->store($source, 'notes.txt', DocumentVisibility::PUBLIC, $this->policy(), 'operations/a');
            rewind($source);
            $nested = $this->service()->store($source, 'notes.txt', DocumentVisibility::PRIVATE, $this->policy(), 'operations/b/nested');
            rewind($source);
            $variant = $this->service()->store($source, 'notes.txt', DocumentVisibility::PRIVATE, $this->policy(), 'operations/C');
        } finally {
            fclose($source);
        }
        $this->repository->requestDeletion($second->id);
        foreach (['operations/a', 'operations/b', 'operations/c'] as $folder) {
            try {
                $recovery->inspectExclusiveFolder($folder);
                self::fail('Ambiguous folder must not be interpreted as a single creation.');
            } catch (\RuntimeException $error) {
                self::assertSame('documents.lifecycle.recovery_conflict', $error->getMessage());
            }
        }
        self::assertNotNull($this->repository->find($first->id));
        self::assertNotNull($this->repository->findDeletion($second->id));
        self::assertNotNull($this->repository->find($nested->id));
        self::assertNotNull($this->repository->find($variant->id));
    }

    private function pendingDocument(string $char): Document
    {
        return new Document(str_repeat($char, 32), 'notes.txt', str_repeat($char, 32).'.txt', 'text/plain', strlen('Example text.'), hash('sha256', 'Example text.'), DocumentVisibility::PRIVATE, new \DateTimeImmutable('2026-12-02T12:00:00Z'));
    }

    public function testPrivateDownloadStreamsWithSafeHeaders(): void
    {
        $source = $this->source();
        try {
            $document = $this->service()->store($source, 'Pièce justificative.txt', DocumentVisibility::PRIVATE, $this->policy());
        } finally {
            fclose($source);
        }
        $factory = new DocumentResponseFactory($this->service());
        $response = $factory->privateDownload($document->id);
        self::assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        self::assertSame((string) $document->size, $response->headers->get('Content-Length'));
        self::assertStringContainsString('attachment;', $response->headers->get('Content-Disposition'));
        self::assertStringContainsString('filename*=', $response->headers->get('Content-Disposition'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        ob_start();
        try {
            $response->sendContent();
            self::assertSame('Example text.', ob_get_contents());
        } finally {
            ob_end_clean();
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('documents.http.preview_not_supported');
        $factory->privatePreview($document->id);
    }

    public function testPrivatePreviewOnlyForSupportedTypes(): void
    {
        $source = fopen('php://temp', 'w+b');
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLttAAAAABJRU5ErkJggg==', true);
        fwrite($source, $bytes);
        rewind($source);
        try {
            $document = $this->service()->store($source, 'image.png', DocumentVisibility::PRIVATE, new UploadPolicy(1024, ['image/png' => 'png']));
        } finally {
            fclose($source);
        }
        $response = (new DocumentResponseFactory($this->service()))->privatePreview($document->id);
        self::assertSame('image/png', $response->headers->get('Content-Type'));
        self::assertStringContainsString('inline;', $response->headers->get('Content-Disposition'));
        ob_start();
        try {
            $response->sendContent();
            self::assertSame($bytes, ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    public function testPrivateResponseRejectsPublicDocumentAndMismatchedSize(): void
    {
        $source = $this->source();
        try {
            $public = $this->service()->store($source, 'notes.txt', DocumentVisibility::PUBLIC, $this->policy());
            rewind($source);
            $private = $this->service()->store($source, 'notes.txt', DocumentVisibility::PRIVATE, $this->policy());
        } finally {
            fclose($source);
        }
        $factory = new DocumentResponseFactory($this->service());
        try {
            $factory->privateDownload($public->id);
            self::fail('Expected private visibility restriction.');
        } catch (\RuntimeException $exception) {
            self::assertSame('documents.lifecycle.not_found', $exception->getMessage());
        }

        file_put_contents($this->root.'/private/'.$private->storageKey, 'short');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('documents.lifecycle.integrity');
        $factory->privateDownload($private->id);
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
