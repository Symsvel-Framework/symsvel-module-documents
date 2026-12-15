<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Image\ImageGeneration;
use SymSvel\Module\Documents\Image\ImageGenerationCreationException;
use SymSvel\Module\Documents\Image\ImageGenerationWriter;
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
