<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\DocumentDeletionException;
use SymSvel\Module\Documents\Recovery\DeletionIntent;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Image\ImageGeneration;
use SymSvel\Module\Documents\Image\ImageGenerationCreationException;
use SymSvel\Module\Documents\Image\ImageGenerationWriter;
use SymSvel\Module\Documents\Image\ImagePublicProjectionService;
use SymSvel\Module\Documents\Persistence\ImagePublicProjectionRepository;
use SymSvel\Module\Documents\Recovery\ImagePublicProjectionRecovery;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Persistence\ImageGenerationRepository;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Recovery\ImageGenerationRecovery;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use SymSvel\Module\Documents\Recovery\RecoveryStatus;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageOperatorInterface;
use SymSvel\Module\Documents\Storage\StorageSpace;
use SymSvel\Module\Documents\Storage\StorageWriteResult;
use SymSvel\Module\Documents\Upload\PreparedUpload;

final class ImageGenerationWriterTest extends TestCase
{
    private Connection $connection;
    private DocumentRepository $documents;
    private ImageGenerationRepository $generations;
    private LocalStorageOperator $storage;
    private string $root;
    private Document $original;

    protected function setUp(): void
    {
        $this->connection = DatabaseFixture::connect();
        DatabaseFixture::migrate($this->connection);
        $this->documents = new DocumentRepository($this->connection);
        $this->generations = new ImageGenerationRepository($this->connection);
        $this->root = sys_get_temp_dir().'/symsvel-generation-write-'.bin2hex(random_bytes(16));
        mkdir($this->root,0700);
        $this->storage = new LocalStorageOperator($this->root);
        // Byte-level fixture; actual decoded images are tested through ImageWorkerClient.
        $bytes = 'immutable original';
        $this->original = new Document(str_repeat('a',32),'source.png','images/source.png','image/png',strlen($bytes),hash('sha256',$bytes),DocumentVisibility::PRIVATE,new \DateTimeImmutable('2026-12-15T06:00:00Z'));
        $source = $this->snapshot($bytes);
        try {
            $this->documents->reserve($this->original);
            $this->storage->write(StorageSpace::PRIVATE,$this->original->storageKey,$source->stream());
            $this->documents->markReady($this->original->id);
        } finally {
            $source->close();
        }
    }

    protected function tearDown(): void
    {
        DatabaseFixture::close($this->connection);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testPhysicalStoreAndFallbackWithoutCopy(): void
    {
        $outputs = $this->outputs();
        try {
            $generation = $this->generation($outputs);
            $this->writer()->store($generation,$outputs);
            self::assertEquals($generation,$this->generations->find($generation->id));
            $recovery = new DocumentRecovery($this->documents,$this->storage);
            foreach ($generation->outputs as $document) {
                self::assertSame(RecoveryStatus::VERIFIED,$recovery->inspectReady($document->id));
            }
            $fallback = ImageGeneration::prepare($this->original,new ImagePolicy(coverMaxWidth:3840),str_repeat('b',64),ImageUsage::Cover,3840,960,false,[]);
            $this->writer()->store($fallback,[]);
            self::assertEquals($this->original,$this->generations->find($fallback->id)->document('cover'));
            self::assertSame(4,(int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_documents'));
            self::assertSame([],$this->generations->pendingIds());
            self::assertSame([],glob($this->root.'/public/*'));
        } finally {
            foreach ($outputs as $output) { $output->close(); }
        }
    }

    public function testAmbiguousWriteAndCorruptReadBackRemainPending(): void
    {
        foreach (['throw','corrupt'] as $mode) {
            $outputs = $this->outputs();
            try {
                $generation = $this->generation($outputs);
                $fault = new class($this->storage,$this->root,$mode) implements StorageOperatorInterface {
                    private int $writes = 0;
                    public function __construct(private LocalStorageOperator $inner,private string $root,private string $mode) {}
                    public function write(StorageSpace $space,string $key,mixed $source): StorageWriteResult
                    {
                        $result = $this->inner->write($space,$key,$source);
                        if (++$this->writes === 2) {
                            if ($this->mode === 'throw') {
                                throw new \RuntimeException('synthetic interruption after write');
                            }
                            file_put_contents($this->root.'/private/'.$key,str_repeat('x',$result->size));
                        }
                        return $result;
                    }
                    public function openRead(StorageSpace $space,string $key): mixed { return $this->inner->openRead($space,$key); }
                    public function exists(StorageSpace $space,string $key): bool { return $this->inner->exists($space,$key); }
                    public function delete(StorageSpace $space,string $key): bool { throw new \LogicException('No compensating deletion'); }
                };
                try {
                    $this->writer($fault)->store($generation,$outputs);
                    self::fail('Expected incomplete generation.');
                } catch (ImageGenerationCreationException $error) {
                    self::assertSame($generation->id,$error->generationId);
                    self::assertSame('documents.lifecycle.incomplete',$error->getMessage());
                }
                self::assertNull($this->generations->find($generation->id));
                self::assertEquals($generation,$this->generations->findPending($generation->id));
                $recovery = new DocumentRecovery($this->documents,$this->storage);
                foreach ($generation->outputs as $document) {
                    self::assertNull($this->documents->find($document->id));
                }
                self::assertSame(RecoveryStatus::VERIFIED,$recovery->inspectCreation($generation->outputs['thumbnail']->id));
                self::assertSame($mode === 'throw' ? RecoveryStatus::VERIFIED : RecoveryStatus::MISMATCH,$recovery->inspectCreation($generation->outputs['list']->id));
                self::assertSame($mode === 'throw' ? RecoveryStatus::NOT_VISIBLE : RecoveryStatus::VERIFIED,$recovery->inspectCreation($generation->outputs['cover']->id));
                self::assertSame(RecoveryStatus::VERIFIED,$recovery->inspectReady($this->original->id));
            } finally {
                foreach ($outputs as $output) { $output->close(); }
            }
        }
    }

    public function testRecoveryPromotesOnlyTheCompleteVerifiedGeneration(): void
    {
        $outputs = $this->outputs();
        try {
            $generation = $this->generation($outputs);
            $this->generations->reserve($generation);
            $recovery = new ImageGenerationRecovery($this->documents,$this->generations,$this->storage);
            $native = new DocumentRecovery($this->documents,$this->storage);
            self::assertSame([$generation->id],$recovery->pendingIds());
            $this->writeSlot($generation,$outputs,'thumbnail');
            $report = $recovery->inspect($generation->id);
            self::assertEquals($generation,$report['generation']);
            self::assertSame(RecoveryStatus::VERIFIED,$report['original']);
            self::assertSame([
                'thumbnail'=>RecoveryStatus::VERIFIED,'list'=>RecoveryStatus::NOT_VISIBLE,'cover'=>RecoveryStatus::NOT_VISIBLE,
            ],$report['outputs']);
            self::assertSame($generation->id,$this->documents->generationIdForOutput($generation->outputs['thumbnail']->id));
            $this->expectConflict(fn () => $native->recoverCreation($generation->outputs['thumbnail']->id));
            $this->expectConflict(fn () => $native->discardConfirmedMissingCreation($generation->outputs['cover']->id));
            $this->expectConflict(fn () => $recovery->recoverCreation($generation->id));
            $this->writeSlot($generation,$outputs,'list');
            $this->writeSlot($generation,$outputs,'cover');
            $originalPath = $this->root.'/private/'.$this->original->storageKey;
            file_put_contents($originalPath,'corrupt original');
            $this->expectConflict(fn () => $recovery->recoverCreation($generation->id));
            file_put_contents($originalPath,'immutable original');
            $recovery->recoverCreation($generation->id);
            self::assertEquals($generation,$this->generations->find($generation->id));
            self::assertNull($recovery->inspect($generation->id));
            self::assertSame([],$recovery->pendingIds());
            $this->expectConflict(fn () => $recovery->abandon($generation->id));
            foreach ($generation->outputs as $output) {
                self::assertSame(RecoveryStatus::VERIFIED,$native->inspectReady($output->id));
            }
        } finally {
            foreach ($outputs as $output) { $output->close(); }
        }
    }

    public function testAbandonmentTransfersAllIntentsWithoutDeletingBytes(): void
    {
        $outputs = $this->outputs();
        try {
            $generation = $this->generation($outputs);
            $this->generations->reserve($generation);
            $this->writeSlot($generation,$outputs,'thumbnail');
            $this->writeSlot($generation,$outputs,'list');
            $recovery = new ImageGenerationRecovery($this->documents,$this->generations,$this->storage);
            $native = new DocumentRecovery($this->documents,$this->storage);
            $list = $generation->outputs['list'];
            $path = $this->root.'/private/'.$list->storageKey;
            file_put_contents($path,'unexpected bytes');
            $this->expectConflict(fn () => $recovery->abandon($generation->id));
            self::assertEquals($generation,$this->generations->findPending($generation->id));
            self::assertSame([],$native->deletionIds());
            file_put_contents($path,'verified synthetic list');

            // An independent business FK prevents the transaction from
            // detaching any of the earlier slots or recording partial intents.
            $this->connection->executeStatement('CREATE TABLE example_relation (document_id VARCHAR(32) NOT NULL, CONSTRAINT fk_example_document FOREIGN KEY (document_id) REFERENCES symsvel_documents(id) ON DELETE RESTRICT)');
            $this->connection->insert('example_relation',['document_id'=>$generation->outputs['cover']->id]);
            try {
                $recovery->abandon($generation->id);
                self::fail('Expected restriction on abandonment.');
            } catch (ForeignKeyConstraintViolationException) {
                self::assertEquals($generation,$this->generations->findPending($generation->id));
                self::assertSame([],$native->deletionIds());
                foreach ($generation->outputs as $output) {
                    self::assertEquals($output,$this->documents->findPending($output->id));
                    self::assertSame($generation->id,$this->documents->generationIdForOutput($output->id));
                }
            }
            $this->connection->delete('example_relation',['document_id'=>$generation->outputs['cover']->id]);
            $ids = $recovery->abandon($generation->id);
            self::assertSame(array_values(array_map(fn (Document $document)=>$document->id,$generation->outputs)),$ids);
            self::assertNull($this->generations->findPending($generation->id));
            self::assertNull($this->generations->find($generation->id));
            foreach ($generation->outputs as $slot=>$output) {
                self::assertNull($this->documents->findPending($output->id));
                self::assertNull($this->documents->generationIdForOutput($output->id));
                self::assertSame($output->storageKey,$this->documents->findDeletion($output->id)->storageKey);
                self::assertSame($slot === 'cover' ? RecoveryStatus::NOT_VISIBLE : RecoveryStatus::PRESENT,$native->inspectDeletion($output->id));
            }
            self::assertFileExists($path);
            self::assertSame(RecoveryStatus::VERIFIED,$native->inspectReady($this->original->id));
            // Separate native recovery operation, after explicit operator
            // confirmation of absence in this test-owned mounted volume.
            $native->resumeDeletion($generation->outputs['thumbnail']->id);
            $native->resumeDeletion($list->id);
            $native->acknowledgeConfirmedMissingDeletion($generation->outputs['cover']->id);
            self::assertSame([],$native->deletionIds());
            self::assertSame(RecoveryStatus::VERIFIED,$native->inspectReady($this->original->id));
        } finally {
            foreach ($outputs as $output) { $output->close(); }
        }
    }

    public function testFallbackGenerationCanBeAbandonedWithoutAnyDeletionIntent(): void
    {
        $generation = ImageGeneration::prepare($this->original,new ImagePolicy(coverMaxWidth:3840),str_repeat('b',64),ImageUsage::Cover,3840,960,false,[]);
        $this->generations->reserve($generation);
        $recovery = new ImageGenerationRecovery($this->documents,$this->generations,$this->storage);
        self::assertSame([],$recovery->abandon($generation->id));
        self::assertNull($recovery->inspect($generation->id));
        $native = new DocumentRecovery($this->documents,$this->storage);
        self::assertSame([],$native->deletionIds());
        self::assertSame(RecoveryStatus::VERIFIED,$native->inspectReady($this->original->id));
    }

    public function testRetirementPreservesOtherGenerationsAndRespectsReferences(): void
    {
        $outputs = $this->outputs();
        try {
            $older = $this->generation($outputs);
            $newer = $this->generation($outputs);
            $this->writer()->store($older,$outputs);
            $this->writer()->store($newer,$outputs);
            $pending = $this->generation($outputs);
            $this->generations->reserve($pending);
            $recovery = new ImageGenerationRecovery($this->documents,$this->generations,$this->storage);
            $native = new DocumentRecovery($this->documents,$this->storage);
            $ids = [$older->id,$newer->id];
            sort($ids,SORT_STRING);
            self::assertSame($ids,$recovery->readyIdsForOriginal($this->original->id));
            self::assertSame([$ids[0]],$recovery->readyIdsForOriginal($this->original->id,1));
            self::assertSame([$ids[1]],$recovery->readyIdsForOriginal($this->original->id,1,$ids[0]));
            self::assertSame([],$recovery->readyIdsForOriginal(str_repeat('f',32)));
            self::assertNull($recovery->inspectReady($pending->id));
            $this->expectConflict(fn () => $recovery->retire($pending->id));
            $report = $recovery->inspectReady($older->id);
            self::assertEquals($older,$report['generation']);
            self::assertSame(RecoveryStatus::VERIFIED,$report['original']);
            self::assertSame(array_fill_keys(['thumbnail','list','cover'],RecoveryStatus::VERIFIED),$report['outputs']);

            $cover = $older->outputs['cover'];
            $path = $this->root.'/private/'.$cover->storageKey;
            file_put_contents($path,'unexpected bytes');
            $this->expectConflict(fn () => $recovery->retire($older->id));
            self::assertSame([],$native->deletionIds());
            file_put_contents($path,'verified synthetic cover');

            // Simulate either a historical generation reference or a direct
            // derivative reference. The fixture cleans this table first.
            $this->connection->executeStatement('CREATE TABLE example_relation (generation_id VARCHAR(32) NULL, document_id VARCHAR(32) NULL, CONSTRAINT fk_example_generation FOREIGN KEY (generation_id) REFERENCES symsvel_image_generations(id) ON DELETE RESTRICT, CONSTRAINT fk_example_document FOREIGN KEY (document_id) REFERENCES symsvel_documents(id) ON DELETE RESTRICT)');
            foreach ([
                ['generation_id'=>$older->id,'document_id'=>null],
                ['generation_id'=>null,'document_id'=>$cover->id],
            ] as $reference) {
                $this->connection->insert('example_relation',$reference);
                try {
                    $recovery->retire($older->id);
                    self::fail('Expected restrictive business reference.');
                } catch (ForeignKeyConstraintViolationException) {
                    self::assertEquals($older,$this->generations->find($older->id));
                    self::assertSame([],$native->deletionIds());
                    foreach ($older->outputs as $output) {
                        self::assertEquals($output,$this->documents->find($output->id));
                        self::assertSame($older->id,$this->documents->generationIdForOutput($output->id));
                        self::assertSame(RecoveryStatus::VERIFIED,$native->inspectReady($output->id));
                    }
                }
                $this->connection->executeStatement('DELETE FROM example_relation');
            }

            $retired = $recovery->retire($older->id);
            self::assertSame(array_values(array_map(fn (Document $document)=>$document->id,$older->outputs)),$retired);
            self::assertNull($recovery->inspectReady($older->id));
            self::assertSame([$newer->id],$recovery->readyIdsForOriginal($this->original->id));
            self::assertEquals($newer,$this->generations->find($newer->id));
            self::assertEquals($pending,$this->generations->findPending($pending->id));
            foreach ($retired as $id) {
                self::assertNull($this->documents->find($id));
                self::assertSame(RecoveryStatus::PRESENT,$native->inspectDeletion($id));
                $native->resumeDeletion($id);
            }
            self::assertSame([],$native->deletionIds());
            self::assertSame(RecoveryStatus::VERIFIED,$native->inspectReady($this->original->id));
            foreach ($newer->outputs as $output) {
                self::assertSame(RecoveryStatus::VERIFIED,$native->inspectReady($output->id));
            }
        } finally {
            foreach ($outputs as $output) { $output->close(); }
        }
    }

    public function testRetiringOriginalOnlyGenerationDoesNotDeleteOriginal(): void
    {
        $generation = ImageGeneration::prepare($this->original,new ImagePolicy(coverMaxWidth:3840),str_repeat('b',64),ImageUsage::Cover,3840,960,false,[]);
        $this->writer()->store($generation,[]);
        $recovery = new ImageGenerationRecovery($this->documents,$this->generations,$this->storage);
        self::assertSame([],$recovery->retire($generation->id));
        self::assertNull($this->generations->find($generation->id));
        $native = new DocumentRecovery($this->documents,$this->storage);
        self::assertSame([],$native->deletionIds());
        self::assertSame(RecoveryStatus::VERIFIED,$native->inspectReady($this->original->id));
        self::assertSame(1,(int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_documents'));
    }

    public function testCoordinatedOriginalDeletionStagesAllIntentsOrRollsBack(): void
    {
        $outputs = $this->outputs();
        try {
            $gallery = $this->generation($outputs);
            $this->writer()->store($gallery,$outputs);
            $fallback = ImageGeneration::prepare($this->original,new ImagePolicy(coverMaxWidth:3840),str_repeat('b',64),ImageUsage::Cover,3840,960,false,[]);
            $this->writer()->store($fallback,[]);
            $native = new DocumentRecovery($this->documents,$this->storage);
            $all = [$gallery->id,$fallback->id];
            $expected = array_values(array_map(fn (Document $document)=>$document->id,$gallery->outputs));
            $expected[] = $this->original->id;
            try {
                $this->generations->requestOriginalDeletionInTransaction($this->original,$all);
                self::fail('An enclosing transaction is required.');
            } catch (\RuntimeException $error) {
                self::assertSame('documents.lifecycle.active_transaction',$error->getMessage());
            }

            // Omitting even a no-copy generation must roll back earlier
            // withdrawals when the original's restrictive FK is checked.
            try {
                $this->connection->transactional(fn ()=>$this->generations->requestOriginalDeletionInTransaction($this->original,[$gallery->id]));
                self::fail('Unlisted generation must protect its original.');
            } catch (ForeignKeyConstraintViolationException) {
                self::assertEquals($gallery,$this->generations->find($gallery->id));
                self::assertEquals($fallback,$this->generations->find($fallback->id));
                self::assertSame([],$native->deletionIds());
            }

            $this->connection->executeStatement('CREATE TABLE example_relation (document_id VARCHAR(32) NOT NULL, CONSTRAINT fk_example_document FOREIGN KEY (document_id) REFERENCES symsvel_documents(id) ON DELETE RESTRICT)');
            $this->connection->insert('example_relation',['document_id'=>$this->original->id]);
            try {
                $this->connection->transactional(fn ()=>$this->generations->requestOriginalDeletionInTransaction($this->original,$all));
                self::fail('External original reference must roll back all intents.');
            } catch (ForeignKeyConstraintViolationException) {
                self::assertEquals($gallery,$this->generations->find($gallery->id));
                self::assertEquals($fallback,$this->generations->find($fallback->id));
                self::assertSame([],$native->deletionIds());
                foreach ($expected as $id) {
                    self::assertSame(RecoveryStatus::VERIFIED,$native->inspectReady($id));
                }
            }

            // Detach the business relation in the same outer transaction.
            // A rollback after native staging must restore it and all bytes.
            $this->connection->beginTransaction();
            try {
                $this->connection->delete('example_relation',['document_id'=>$this->original->id]);
                self::assertSame($expected,$this->generations->requestOriginalDeletionInTransaction($this->original,$all));
                foreach ($expected as $id) {
                    self::assertSame(RecoveryStatus::PRESENT,$native->inspectDeletion($id));
                }
            } finally {
                $this->connection->rollBack();
            }
            self::assertSame($this->original->id,$this->connection->fetchOne('SELECT document_id FROM example_relation'));
            self::assertEquals($gallery,$this->generations->find($gallery->id));
            self::assertSame([],$native->deletionIds());

            $ids = $this->connection->transactional(function () use ($all): array {
                $this->connection->delete('example_relation',['document_id'=>$this->original->id]);
                return $this->generations->requestOriginalDeletionInTransaction($this->original,$all);
            });
            self::assertSame($expected,$ids);
            self::assertNull($this->generations->find($gallery->id));
            self::assertNull($this->generations->find($fallback->id));
            foreach ($ids as $id) {
                self::assertNull($this->documents->find($id));
                self::assertSame(RecoveryStatus::PRESENT,$native->inspectDeletion($id));
                // Separate explicit maintenance operation after DB commit.
                $native->resumeDeletion($id);
            }
            self::assertSame([],$native->deletionIds());
        } finally {
            foreach ($outputs as $output) { $output->close(); }
        }
    }

    public function testPreparedDeletionRequiresExactIntentAndAtomicAcknowledgement(): void
    {
        $outputs = $this->outputs();
        try {
            $gallery = $this->generation($outputs);
            $this->writer()->store($gallery,$outputs);
            $service = new DocumentService($this->documents,$this->storage,new StorageUrlResolver('',backendOrigin:'https://example.test'));
            $recovery = new DocumentRecovery($this->documents,$this->storage);
            $ids = $this->connection->transactional(fn ()=>$this->generations->requestOriginalDeletionInTransaction($this->original,[$gallery->id]));
            $intent = $this->documents->findDeletion($ids[0]);
            self::assertInstanceOf(DeletionIntent::class,$intent);
            $wrongKey = $this->original->storageKey;
            $wrong = new DeletionIntent($intent->id,$wrongKey,DocumentVisibility::PRIVATE,hash('sha256','private'."\0".$wrongKey));
            try {
                $service->deletePreparedBytes($wrong);
                self::fail('Mismatched intent must not touch the disk.');
            } catch (DocumentDeletionException $error) {
                self::assertSame($intent->id,$error->documentId);
                self::assertSame('documents.lifecycle.recovery_conflict',$error->getPrevious()->getMessage());
            }
            foreach ($ids as $id) {
                self::assertSame(RecoveryStatus::PRESENT,$recovery->inspectDeletion($id));
            }

            // Even corrupted/reused live metadata must block a prepared delete.
            $output = $gallery->outputs['thumbnail'];
            $this->documents->insert($output);
            try {
                $service->deletePreparedBytes($intent);
                self::fail('Live target must block prepared deletion.');
            } catch (DocumentDeletionException $error) {
                self::assertSame('documents.lifecycle.recovery_conflict',$error->getPrevious()->getMessage());
            }
            $this->connection->delete('symsvel_documents',['id'=>$output->id]);
            $this->connection->beginTransaction();
            try {
                try {
                    $service->deletePreparedBytes($intent);
                    self::fail('Filesystem mutation inside transaction must be refused.');
                } catch (\RuntimeException $error) {
                    self::assertSame('documents.lifecycle.active_transaction',$error->getMessage());
                }
            } finally {
                $this->connection->rollBack();
            }
            self::assertSame(RecoveryStatus::PRESENT,$recovery->inspectDeletion($intent->id));
            $service->deletePreparedBytes($intent);
            self::assertEquals($intent,$this->documents->findDeletion($intent->id));
            self::assertSame(RecoveryStatus::NOT_VISIBLE,$recovery->inspectDeletion($intent->id));
            try {
                $service->deletePreparedBytes($intent);
                self::fail('Missing bytes must not be acknowledged online.');
            } catch (DocumentDeletionException $error) {
                self::assertSame('documents.lifecycle.deletion_incomplete',$error->getPrevious()->getMessage());
            }
            try {
                $this->documents->completeDeletionIntentInTransaction($intent);
                self::fail('Acknowledgement requires enclosing transaction.');
            } catch (\RuntimeException $error) {
                self::assertSame('documents.lifecycle.active_transaction',$error->getMessage());
            }

            $this->connection->beginTransaction();
            try {
                $this->documents->completeDeletionIntentInTransaction($intent);
                self::assertNull($this->documents->findDeletion($intent->id));
            } finally {
                $this->connection->rollBack();
            }
            // Simulated interruption after unlink, before business commit.
            self::assertEquals($intent,$this->documents->findDeletion($intent->id));
            self::assertSame(RecoveryStatus::NOT_VISIBLE,$recovery->inspectDeletion($intent->id));
            $this->connection->transactional(fn ()=>$this->documents->completeDeletionIntentInTransaction($intent));
            self::assertNull($this->documents->findDeletion($intent->id));

            foreach (array_slice($ids,1) as $id) {
                $current = $this->documents->findDeletion($id);
                $service->deletePreparedBytes($current);
                $this->connection->transactional(fn ()=>$this->documents->completeDeletionIntentInTransaction($current));
            }
            self::assertSame([],$recovery->deletionIds());
        } finally {
            foreach ($outputs as $output) { $output->close(); }
        }
    }

    public function testProjectionWithdrawalAndInterruptedPublicationPreserveNativeEvidence(): void
    {
        $outputs = $this->outputs();
        try {
            $generation = $this->generation($outputs);
            $this->writer()->store($generation,$outputs);
            $projections = new ImagePublicProjectionRepository($this->connection);
            $publisher = new ImagePublicProjectionService($this->documents,$this->generations,$projections,$this->storage);
            $native = new DocumentRecovery($this->documents,$this->storage);
            $recovery = new ImagePublicProjectionRecovery($this->documents,$projections,$native);
            $id = str_repeat('d',32);
            $projection = $publisher->prepare($generation->id,'thumbnail',$id);
            self::assertSame('prepared',$recovery->inspect($id)['state']);
            self::assertSame(RecoveryStatus::NOT_VISIBLE,$recovery->inspect($id)['public']);
            $this->expectConflict(fn ()=>$recovery->recoverAuthorizedCreation($id));

            // Simulate process death after the public link and before
            // metadata promotion, using byte-level fixtures.
            $projections->claim($projection);
            $this->expectConflict(fn ()=>$recovery->recoverAuthorizedCreation($id));
            $this->storage->write(StorageSpace::PUBLIC,$projection->document->storageKey,$outputs['thumbnail']->stream());
            self::assertSame('publishing',$recovery->inspect($id)['state']);
            self::assertSame(RecoveryStatus::VERIFIED,$recovery->inspect($id)['public']);
            $recovery->recoverAuthorizedCreation($id);
            self::assertEquals($projection,$projections->find($id));
            self::assertSame('ready',$recovery->inspect($id)['state']);

            $this->connection->executeStatement('CREATE TABLE example_relation (document_id VARCHAR(32) NOT NULL, CONSTRAINT fk_example_document FOREIGN KEY (document_id) REFERENCES symsvel_documents(id) ON DELETE RESTRICT)');
            $this->connection->insert('example_relation',['document_id'=>$id]);
            try {
                $this->connection->transactional(fn ()=>$projections->requestWithdrawalInTransaction($projection));
                self::fail('Live public reference must protect projection.');
            } catch (ForeignKeyConstraintViolationException) {
                self::assertEquals($projection,$projections->find($id));
                self::assertNull($this->documents->findDeletion($id));
            }
            $this->connection->beginTransaction();
            try {
                $this->connection->delete('example_relation',['document_id'=>$id]);
                $projections->requestWithdrawalInTransaction($projection);
                self::assertSame(RecoveryStatus::PRESENT,$recovery->inspectWithdrawal($id));
            } finally { $this->connection->rollBack(); }
            self::assertEquals($projection,$projections->find($id));
            self::assertNull($this->documents->findDeletion($id));
            $intent = $this->connection->transactional(function () use ($projections,$projection,$id): DeletionIntent {
                $this->connection->delete('example_relation',['document_id'=>$id]);
                return $projections->requestWithdrawalInTransaction($projection);
            });
            self::assertNull($projections->find($id));
            self::assertSame(RecoveryStatus::PRESENT,$recovery->inspectWithdrawal($id));
            $this->expectConflict(fn ()=>$publisher->prepare($generation->id,'thumbnail',$id));
            $publisher->deleteWithdrawnBytes($intent);
            self::assertSame(RecoveryStatus::NOT_VISIBLE,$recovery->inspectWithdrawal($id));
            self::assertEquals($intent,$this->documents->findDeletion($id));
            try {
                $publisher->deleteWithdrawnBytes($intent);
                self::fail('Missing public bytes must retain deletion evidence.');
            } catch (DocumentDeletionException $error) {
                self::assertSame('documents.lifecycle.deletion_incomplete',$error->getPrevious()->getMessage());
            }
            $this->connection->beginTransaction();
            try {
                $this->documents->completePublicProjectionDeletionInTransaction($intent);
                self::assertNull($this->documents->findDeletion($id));
            } finally { $this->connection->rollBack(); }
            self::assertEquals($intent,$this->documents->findDeletion($id));
            $this->connection->transactional(fn ()=>$this->documents->completePublicProjectionDeletionInTransaction($intent));
            self::assertNull($this->documents->findDeletion($id));

            // Republishing uses a fresh opaque ID. Abandonment of an
            // unpublished preparation still creates a deletion intent.
            $fresh = str_repeat('e',32);
            $new = $publisher->prepare($generation->id,'thumbnail',$fresh);
            self::assertNotSame($projection->document->storageKey,$new->document->storageKey);
            $report = $recovery->inspectAbandonable($fresh);
            $missing = $this->connection->transactional(fn ()=>$projections->requestIncompleteWithdrawalInTransaction($report['projection'],$report['state']));
            self::assertSame(RecoveryStatus::NOT_VISIBLE,$recovery->inspectWithdrawal($fresh));
            self::assertEquals($missing,$this->documents->findDeletion($fresh));
            // Fixture independently verifies the exact path is absent.
            self::assertFileDoesNotExist($this->root.'/public/'.$new->document->storageKey);
            $this->connection->transactional(fn ()=>$this->documents->completePublicProjectionDeletionInTransaction($missing));
            self::assertSame([],$native->deletionIds());
            self::assertEquals($generation,$this->generations->find($generation->id));
            self::assertSame(RecoveryStatus::VERIFIED,$native->inspectReady($this->original->id));
            foreach ($generation->outputs as $output) {
                self::assertSame(RecoveryStatus::VERIFIED,$native->inspectReady($output->id));
            }
        } finally {
            foreach ($outputs as $output) { $output->close(); }
        }
    }

    private function writeSlot(ImageGeneration $generation,array $outputs,string $slot): void
    {
        $this->storage->write(StorageSpace::PRIVATE,$generation->outputs[$slot]->storageKey,$outputs[$slot]->stream());
    }

    private function expectConflict(callable $work): void
    {
        try {
            $work();
            self::fail('Expected recovery conflict.');
        } catch (\RuntimeException $error) {
            self::assertSame('documents.lifecycle.recovery_conflict',$error->getMessage());
        }
    }

    private function writer(?StorageOperatorInterface $storage = null): ImageGenerationWriter
    {
        return new ImageGenerationWriter($this->documents,$this->generations,$storage ?? $this->storage);
    }

    private function snapshot(string $bytes): PreparedUpload
    {
        $stream = tmpfile();
        fwrite($stream,$bytes);
        fflush($stream);
        return new PreparedUpload($stream,'fixture.png','image/png','png',strlen($bytes),hash('sha256',$bytes));
    }

    private function outputs(): array
    {
        $outputs = [];
        foreach (['thumbnail','list','cover'] as $slot) {
            $outputs[$slot] = $this->snapshot('verified synthetic '.$slot);
        }
        return $outputs;
    }

    private function generation(array $outputs): ImageGeneration
    {
        return ImageGeneration::prepare($this->original,new ImagePolicy(),str_repeat('b',64),ImageUsage::Gallery,3840,960,true,$outputs);
    }
}
