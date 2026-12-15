<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Image\ImageGeneration;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Persistence\ImageGenerationRepository;
use SymSvel\Module\Documents\Upload\PreparedUpload;

final class ImageGenerationRepositoryTest extends TestCase
{
    private Connection $connection;
    private DocumentRepository $documents;
    private ImageGenerationRepository $generations;
    private Document $original;

    protected function setUp(): void
    {
        $this->connection = DatabaseFixture::connect();
        DatabaseFixture::migrate($this->connection);
        $this->documents = new DocumentRepository($this->connection);
        $this->generations = new ImageGenerationRepository($this->connection);
        $this->original = new Document(str_repeat('a',32),'source.png','images/source.png','image/png',100,str_repeat('b',64),DocumentVisibility::PRIVATE,new \DateTimeImmutable('2026-12-15T06:00:00Z'));
        $this->documents->insert($this->original);
    }

    protected function tearDown(): void
    {
        DatabaseFixture::close($this->connection);
    }

    public function testSeparateImmutableGenerationsAndOriginalReferences(): void
    {
        $gallery = $this->generation(ImageUsage::Gallery);
        $cover = $this->generation(ImageUsage::Cover);
        $this->generations->reserve($gallery);
        $this->generations->reserve($cover);
        self::assertNotSame($gallery->id,$cover->id);
        self::assertNotSame($gallery->outputs['cover']->storageKey,$cover->outputs['cover']->storageKey);
        self::assertNull($this->generations->find($gallery->id));
        self::assertEquals($gallery,$this->generations->findPending($gallery->id));
        self::assertSame($this->original,$gallery->document('modal'));
        $ids = [$gallery->id,$cover->id];
        sort($ids,SORT_STRING);
        self::assertSame([$ids[0]],$this->generations->pendingIds(1));
        self::assertSame([$ids[1]],$this->generations->pendingIds(1,$ids[0]));

        foreach ([$gallery,$cover] as $generation) {
            foreach ($generation->outputs as $output) {
                self::assertNull($this->documents->find($output->id));
                self::assertEquals($output,$this->documents->findPending($output->id));
                try {
                    $this->documents->markReady($output->id);
                    self::fail('Standalone promotion must refuse generation derivatives.');
                } catch (\RuntimeException $error) {
                    self::assertSame('documents.lifecycle.recovery_conflict',$error->getMessage());
                }
            }
            // Metadata-only fixture; physical verification is qualified by the writer tests.
            $this->generations->promoteVerified($generation);
            foreach ($generation->outputs as $output) {
                self::assertEquals($output,$this->documents->find($output->id));
            }
            self::assertEquals($generation,$this->generations->find($generation->id));
        }

        $fallback = ImageGeneration::prepare($this->original,new ImagePolicy(coverMaxWidth:3840),str_repeat('c',64),ImageUsage::Cover,3840,960,false,[]);
        $this->generations->reserve($fallback);
        $this->generations->promoteVerified($fallback);
        self::assertEquals($this->original,$this->generations->find($fallback->id)->document('cover'));
        self::assertSame(5,(int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_documents'));
        self::assertSame([],$this->generations->pendingIds());

        foreach ([$this->original->id,$cover->outputs['cover']->id] as $id) {
            try {
                $this->documents->requestDeletion($id);
                self::fail('Referenced document must be protected.');
            } catch (ForeignKeyConstraintViolationException) {
                self::assertNotNull($this->documents->find($id));
                self::assertNull($this->documents->findDeletion($id));
            }
        }
    }

    public function testReservationIsAtomicAndCorruptionFailsClosed(): void
    {
        $generation = $this->generation(ImageUsage::Gallery);
        // Force a conflict on the last derivative; earlier reserves and the
        // generation row must roll back together.
        $this->documents->insert($generation->outputs['cover']);
        try {
            $this->generations->reserve($generation);
            self::fail('Expected unique conflict.');
        } catch (UniqueConstraintViolationException) {
            self::assertNull($this->generations->findPending($generation->id));
            self::assertNull($this->documents->findPending($generation->outputs['thumbnail']->id));
            self::assertNull($this->documents->findPending($generation->outputs['list']->id));
        }
        $cover = $this->generation(ImageUsage::Cover);
        $this->generations->reserve($cover);
        $this->connection->update('symsvel_image_generations',['original_sha256'=>str_repeat('0',64)],['id'=>$cover->id]);
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('documents.metadata.corrupt');
        $this->generations->findPending($cover->id);
    }

    public function testPromotionRollsBackEarlierDerivativesOnLaterConflict(): void
    {
        $generation = $this->generation(ImageUsage::Gallery);
        $this->generations->reserve($generation);
        // Simulate inconsistent legacy/operator metadata on the last slot.
        $this->connection->update('symsvel_documents',['state'=>'ready'],['id'=>$generation->outputs['cover']->id]);
        try {
            $this->generations->promoteVerified($generation);
            self::fail('Expected atomic promotion conflict.');
        } catch (\RuntimeException $error) {
            self::assertSame('documents.lifecycle.incomplete',$error->getMessage());
        }
        self::assertNull($this->generations->find($generation->id));
        self::assertEquals($generation,$this->generations->findPending($generation->id));
        foreach (['thumbnail','list'] as $slot) {
            self::assertNull($this->documents->find($generation->outputs[$slot]->id));
            self::assertEquals($generation->outputs[$slot],$this->documents->findPending($generation->outputs[$slot]->id));
        }
    }

    public function testExplicitAttemptIdentityCannotReplacePendingOrReadyGeneration(): void
    {
        $id = str_repeat('e',32);
        $policy = new ImagePolicy(coverMaxWidth:3840);
        $first = ImageGeneration::prepare($this->original,$policy,str_repeat('c',64),ImageUsage::Cover,3840,960,false,[],generationId:$id);
        $second = ImageGeneration::prepare($this->original,$policy,str_repeat('d',64),ImageUsage::Cover,3840,960,false,[],generationId:$id);
        $this->generations->assertUnusedId($id);
        $this->generations->reserve($first);
        foreach (['pending','ready'] as $state) {
            if ($state === 'ready') {
                $this->generations->promoteVerified($first);
            }
            try {
                $this->generations->assertUnusedId($id);
                self::fail('Expected existing ID conflict.');
            } catch (\RuntimeException $error) {
                self::assertSame('documents.lifecycle.recovery_conflict',$error->getMessage());
            }
            try {
                $this->generations->reserve($second);
                self::fail('Primary key must prevent replacement.');
            } catch (UniqueConstraintViolationException) {
                self::assertEquals($first,$state === 'ready' ? $this->generations->find($id) : $this->generations->findPending($id));
            }
        }
        self::assertSame(1,(int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_image_generations'));
        self::assertSame(1,(int)$this->connection->fetchOne('SELECT COUNT(*) FROM symsvel_documents'));
    }

    public function testDerivativeCannotBecomeAnOriginal(): void
    {
        $gallery = $this->generation(ImageUsage::Gallery);
        $this->generations->reserve($gallery);
        $this->generations->promoteVerified($gallery);
        $output = $gallery->outputs['thumbnail'];
        self::assertEquals($this->original,$this->documents->findImageOriginal($this->original->id));
        self::assertEquals($output,$this->documents->find($output->id));
        self::assertNull($this->documents->findImageOriginal($output->id));
        $policy = new ImagePolicy();
        $invalid = ImageGeneration::prepare($output,$policy,str_repeat('c',64),ImageUsage::Cover,160,40,false,[]);
        try {
            $this->generations->reserve($invalid);
            self::fail('A generated derivative must not be a generation source.');
        } catch (\RuntimeException $error) {
            self::assertSame('documents.lifecycle.incomplete',$error->getMessage());
        }
        self::assertNull($this->generations->findPending($invalid->id));
        self::assertEquals($gallery,$this->generations->find($gallery->id));

        // A corrupted source reference must fail closed on historical reads.
        $fallback = ImageGeneration::prepare($this->original,$policy,str_repeat('c',64),ImageUsage::Cover,160,40,false,[]);
        $this->generations->reserve($fallback);
        $this->generations->promoteVerified($fallback);
        $this->connection->update('symsvel_image_generations',[
            'original_id'=>$output->id,'original_sha256'=>$output->sha256,
        ],['id'=>$fallback->id]);
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('documents.metadata.corrupt');
        $this->generations->find($fallback->id);
    }

    public function testStoredPlanVersionIsRequiredForHistoricalReads(): void
    {
        $generation = $this->generation(ImageUsage::Gallery);
        $this->generations->reserve($generation);
        self::assertSame(1,$generation->plan->version);
        self::assertSame(1,(int)$this->connection->fetchOne(
            'SELECT plan_version FROM symsvel_image_generations WHERE id = ?',[$generation->id],
        ));
        self::assertSame(1,$this->generations->findPending($generation->id)->plan->version);
        $this->generations->promoteVerified($generation);
        self::assertEquals($generation,$this->generations->find($generation->id));
        $this->connection->update('symsvel_image_generations',['plan_version'=>999],['id'=>$generation->id]);
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('documents.metadata.corrupt');
        $this->generations->find($generation->id);
    }

    private function generation(ImageUsage $usage): ImageGeneration
    {
        $outputs = [];
        foreach ($usage === ImageUsage::Gallery ? ['thumbnail','list','cover'] : ['cover'] as $slot) {
            // Metadata contract test: the raster worker is qualified elsewhere.
            $outputs[$slot] = new PreparedUpload(tmpfile(),$slot.'.png','image/png','png',10,str_repeat('d',64));
        }
        try {
            return ImageGeneration::prepare($this->original,new ImagePolicy(),str_repeat('c',64),$usage,3840,960,true,$outputs);
        } finally {
            foreach ($outputs as $output) {
                $output->close();
            }
        }
    }
}
