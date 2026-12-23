<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\GdCapabilities;
use SymSvel\Module\Documents\Image\ImagePreflight;
use SymSvel\Module\Documents\Image\ImageDecodeBudget;
use SymSvel\Module\Documents\Image\ImageWorkerRejected;
use SymSvel\Module\Documents\Image\ImageWorkerRejection;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImageProcessingLock;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Image\ImageWorkerSupervisor;
use SymSvel\Module\Documents\Image\ImageWorkerWorkspace;
use SymSvel\Module\Documents\Image\ImageWorkerClient;
use SymSvel\Module\Documents\Image\ImageWorkerClientFactory;
use SymSvel\Module\Documents\Image\ImageGenerationService;
use SymSvel\Module\Documents\Image\ImageGeneration;
use SymSvel\Module\Documents\Image\ImageImportConfirmation;
use SymSvel\Module\Documents\Image\ImageGenerationWriter;
use SymSvel\Module\Documents\Image\ImageWorkerRequest;
use SymSvel\Module\Documents\Image\LinuxImageWorkerLimits;
use SymSvel\Module\Documents\Upload\PreparedUpload;
use SymSvel\Module\Documents\Upload\UploadPreparer;
use SymSvel\Module\Documents\UploadPolicy;
use SymSvel\Module\Documents\Tests\Fixtures\PngCaptureFixture;

final class ImageWorkerGenerationTest extends TestCase
{
    private string $root;
    private const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_setrlimit')
            || !function_exists('pcntl_alarm') || !function_exists('proc_open')
            || !function_exists('imagepng') || !function_exists('imagecreatefrompng')) {
            if (getenv('SYMSVEL_DOCUMENTS_QUALIFY_GD') === '1') {
                self::fail('Linux generation qualification prerequisites unavailable.');
            }
            self::markTestSkipped('Linux generation qualification prerequisites unavailable.');
        }
        $this->root = sys_get_temp_dir().'/symsvel-generation-'.bin2hex(random_bytes(16));
        self::assertTrue(mkdir($this->root, 0700));
        self::assertTrue(mkdir($this->root.'/system', 0700));
        self::assertTrue(mkdir($this->root.'/private', 0700));
        self::assertTrue(mkdir($this->root.'/public', 0755));
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            $this->removeTree($this->root);
        }
    }

    public function testRealWorkerGeneratesBothUsagesAndOriginalReferences(): void
    {
        $source = $this->source();
        $original = stream_get_contents($source->stream());
        $policy = new ImagePolicy(coverMaxWidth:1920);
        try {
            // Wide source: gallery generates three slots and references the
            // original for modal, while Cover generates a single 1920x480.
            $this->qualify($source, $policy, ImageUsage::Gallery, ['thumbnail','list','cover'], true);
            $this->qualify($source, $policy, ImageUsage::Cover, ['cover'], false);
            $this->qualify($source, new ImagePolicy(coverMaxWidth:3840), ImageUsage::Cover, [], false);
            self::assertSame($original, stream_get_contents($source->stream()));
            self::assertSame(hash('sha256', $original), $source->sha256);
            self::assertSame([], glob($this->root.'/public/*'));
            self::assertSame([], glob($this->root.'/private/*'));
            self::assertSame([], glob($this->root.'/system/documents-image-work-*'));
            self::assertFileExists($this->root.'/system/documents-image-processing.lock');
        } finally {
            $source->close();
        }
    }

    public function testRejectionAndContentionLeaveNoSuccessfulResult(): void
    {
        $source = $this->source();
        $policy = new ImagePolicy();
        try {
            // Missing gallery warning confirmation and a one-byte output
            // ceiling both refuse the job. No successful report or variant.
            foreach ([
                [ImageUsage::Gallery, false, 1048576, ImageWorkerRejection::ConfirmationRequired],
                [ImageUsage::Cover, false, 1, ImageWorkerRejection::VariantTooLarge],
            ] as [$usage,$confirmed,$limit,$reason]) {
                $preflight = $this->preflight($source,$policy,$usage,$limit);
                $workspace = ImageWorkerWorkspace::stage($this->root, $source, $policy->maxBytes);
                try {
                    $this->runWorker($workspace,$source,$policy,$usage,$confirmed,$limit,$preflight->fingerprint());
                    self::fail('Expected typed generation refusal.');
                } catch (ImageWorkerRejected $error) {
                    self::assertSame($reason,$error->reason);
                }
                self::assertSame(['.','..','source.bin'], scandir($workspace->directory()));
                $workspace->cleanup();
            }

            $preflight = $this->preflight($source,$policy,ImageUsage::Cover,1048576);
            $workspace = ImageWorkerWorkspace::stage($this->root, $source, $policy->maxBytes);
            (new ImageProcessingLock($this->root))->run(function () use ($workspace,$source,$policy,$preflight): void {
                $this->reject(fn () => $this->runWorker($workspace,$source,$policy,ImageUsage::Cover,false,1048576,$preflight->fingerprint()), 'documents.upload.image_processing_busy');
            });
            self::assertSame(['.','..','source.bin'], scandir($workspace->directory()));
            $workspace->cleanup();
            // The next actual worker must acquire the same permanent lock.
            $this->qualify($source, $policy, ImageUsage::Cover, ['cover'], false);
        } finally {
            $source->close();
        }
    }

    private function qualify(PreparedUpload $source, ImagePolicy $policy, ImageUsage $usage, array $expectedSlots, bool $confirmed): void
    {
        $preflight = $this->preflight($source,$policy,$usage,1048576);
        $workspace = ImageWorkerWorkspace::stage($this->root, $source, $policy->maxBytes);
        $this->runWorker($workspace,$source,$policy,$usage,$confirmed,1048576,$preflight->fingerprint());
        self::assertSame(3840,$preflight->width);
        self::assertSame(960,$preflight->height);
        $expected = $preflight->plan;
        $collected = $workspace->collectResult($source, $policy, $expected, $confirmed, 1048576);
        try {
            self::assertSame($expectedSlots, array_keys($collected));
            $workspace->cleanup();
            foreach ($collected as $slot => $output) {
                $bytes = stream_get_contents($output->stream());
                self::assertSame($output->sha256,hash('sha256',$bytes));
                $raster = imagecreatefromstring($bytes);
                self::assertInstanceOf(\GdImage::class,$raster);
                self::assertSame($expected->variants[$slot]['width'],imagesx($raster));
                self::assertSame($expected->variants[$slot]['height'],imagesy($raster));
                self::assertSame(80,imagecolorsforindex($raster,imagecolorat($raster,0,0))['alpha']);
            }
        } finally {
            foreach ($collected as $output) {
                $output->close();
            }
        }
    }

    public function testChangedPreflightCannotAuthorizeGeneration(): void
    {
        $source = $this->source();
        $policy = new ImagePolicy();
        try {
            $report = $this->preflight($source,$policy,ImageUsage::Gallery,1048576);
            self::assertTrue($report->plan->requiresConfirmation());
            foreach ([
                [new ImagePolicy(coverMaxWidth:1600),ImageUsage::Gallery,self::REVISION,1048576],
                [$policy,ImageUsage::Cover,self::REVISION,1048576],
                [$policy,ImageUsage::Gallery,str_repeat('b',64),1048576],
                [$policy,ImageUsage::Gallery,self::REVISION,1],
            ] as [$current,$usage,$revision,$limit]) {
                $workspace = ImageWorkerWorkspace::stage($this->root,$source,$current->maxBytes);
                try {
                    $this->runWorker($workspace,$source,$current,$usage,true,$limit,$report->fingerprint(),$revision);
                    self::fail('Expected stale preflight refusal.');
                } catch (ImageWorkerRejected $error) {
                    self::assertSame(ImageWorkerRejection::PreflightChanged,$error->reason);
                    self::assertSame(['.','..','source.bin'],scandir($workspace->directory()));
                } finally {
                    $workspace->cleanup();
                }
            }
        } finally {
            $source->close();
        }
    }

    private function preflight(PreparedUpload $source, ImagePolicy $policy, ImageUsage $usage, int $limit): ImagePreflight
    {
        $workspace = ImageWorkerWorkspace::stage($this->root,$source,$policy->maxBytes);
        try {
            $this->runWorker($workspace,$source,$policy,$usage,false,$limit,'-',self::REVISION,'preflight');
            return $workspace->collectPreflight($source,$policy,self::REVISION,new ImageDecodeBudget(4_000_000,128*1024*1024),$limit,$usage);
        } finally {
            $workspace->cleanup();
        }
    }

    private function runWorker(ImageWorkerWorkspace $workspace, PreparedUpload $source, ImagePolicy $policy, ImageUsage $usage, bool $confirmed, int $limit, string $fingerprint, string $revision = self::REVISION, string $mode = 'generate'): void
    {
        $supervisor = new ImageWorkerSupervisor(PHP_BINARY, dirname(__DIR__,2).'/bin/image-worker.php', 30);
        $configuration = ImageWorkerRequest::encodeFor(
            $source,$policy,$revision,$usage,new ImageDecodeBudget(4_000_000,128*1024*1024),
            new LinuxImageWorkerLimits(768*1024*1024,15,25,16*1024*1024),
            $limit,null,$mode,$confirmed,$fingerprint,
        );
        $supervisor->run([dirname(__DIR__,3).'/vendor/autoload.php',$this->root,$workspace->directory(),$configuration]);
    }

    public function testNativeClientOwnsBothPhasesAndRejectsStaleConfirmation(): void
    {
        $source = $this->source();
        $policy = new ImagePolicy();
        $client = new ImageWorkerClient(
            $this->root,new ImageDecodeBudget(4_000_000,128*1024*1024),
            new LinuxImageWorkerLimits(768*1024*1024,15,25,16*1024*1024),
            1048576,30,PHP_BINARY,
        );
        try {
            $client->qualify();
            $report = $client->preflight($source,$policy,self::REVISION,ImageUsage::Gallery);
            self::assertSame(['modal'],$report->plan->insufficient);
            self::assertSame([],glob($this->root.'/system/documents-image-work-*'));
            foreach ([
                [self::REVISION,false,'documents.upload.image_confirmation_required'],
                [str_repeat('b',64),true,'documents.upload.image_preflight_changed'],
            ] as [$revision,$confirmed,$key]) {
                try {
                    $client->generate($source,$policy,$revision,ImageUsage::Gallery,$report,$confirmed);
                    self::fail('Expected preflight refusal.');
                } catch (\DomainException $error) {
                    self::assertSame($key,$error->getMessage());
                }
                self::assertSame([],glob($this->root.'/system/documents-image-work-*'));
            }
            $outputs = $client->generate($source,$policy,self::REVISION,ImageUsage::Gallery,$report,true);
            try {
                self::assertSame(['thumbnail','list','cover'],array_keys($outputs));
                self::assertSame([],glob($this->root.'/system/documents-image-work-*'));
                foreach ($outputs as $output) {
                    self::assertSame($output->sha256,hash('sha256',stream_get_contents($output->stream())));
                }
            } finally {
                foreach ($outputs as $output) {
                    $output->close();
                }
            }
            (new ImageProcessingLock($this->root))->run(function () use ($client,$source,$policy): void {
                $this->reject(fn () => $client->preflight($source,$policy,self::REVISION,ImageUsage::Cover),
                    'documents.upload.image_processing_busy');
            });
            self::assertSame([],glob($this->root.'/system/documents-image-work-*'));
        } finally {
            $source->close();
        }
    }

    public function testWrongExecutableCannotQualify(): void
    {
        $client = new ImageWorkerClient(
            $this->root,new ImageDecodeBudget(4_000_000,128*1024*1024),
            new LinuxImageWorkerLimits(768*1024*1024,15,25,16*1024*1024),
            1048576,30,'/bin/true',
        );
        $this->reject(fn () => $client->qualify(),'documents.upload.image_worker_failed');
        self::assertSame([],glob($this->root.'/system/documents-image-work-*'));
    }

    public function testRealWorkerPersistsPrivateGenerationsFromExistingOriginal(): void
    {
        $connection = DatabaseFixture::connect();
        try {
            DatabaseFixture::migrate($connection);
            $documents = new \SymSvel\Module\Documents\Persistence\DocumentRepository($connection);
            $generations = new \SymSvel\Module\Documents\Persistence\ImageGenerationRepository($connection);
            $storage = new \SymSvel\Module\Documents\Storage\LocalStorageOperator($this->root);
            $documentService = new \SymSvel\Module\Documents\DocumentService(
                $documents,$storage,new \SymSvel\Module\Documents\Storage\StorageUrlResolver('', backendOrigin: 'https://example.test'),
            );
            $source = $this->source();
            try {
                $original = $documentService->store($source->stream(),'fixture.png',\SymSvel\Module\Documents\DocumentVisibility::PRIVATE,new UploadPolicy(1048576,['image/png'=>'png']));
            } finally {
                $source->close();
            }
            $client = new ImageWorkerClient(
                $this->root,new ImageDecodeBudget(4_000_000,128*1024*1024),
                new LinuxImageWorkerLimits(768*1024*1024,15,25,16*1024*1024),1048576,30,PHP_BINARY,
            );
            $service = new ImageGenerationService($documents,$storage,$client,new ImageGenerationWriter($documents,$generations,$storage));
            $policy = new ImagePolicy();
            foreach ([ImageUsage::Gallery,ImageUsage::Cover] as $usage) {
                $started = hrtime(true);
                $report = $service->preflight($original->id,$policy,self::REVISION,$usage);
                $preflightFinished = hrtime(true);
                $generation = $service->generate($original->id,$policy,self::REVISION,$usage,$report,$usage === ImageUsage::Gallery);
                $finished = hrtime(true);
                if (getenv('SYMSVEL_DOCUMENTS_QUALIFY_GD') === '1') {
                    fwrite(STDOUT, PHP_EOL.json_encode([
                        'benchmark'=>'image_generation_persistence',
                        'database'=>getenv('SYMSVEL_DOCUMENTS_TEST_ENGINE') ?: 'sqlite',
                        'usage'=>$usage->value,'width'=>$report->width,'height'=>$report->height,
                        'source_bytes'=>$original->size,'generated_slots'=>count($generation->outputs),
                        'preflight_ms'=>round(($preflightFinished-$started)/1e6,2),
                        'generation_persistence_ms'=>round(($finished-$preflightFinished)/1e6,2),
                        'total_ms'=>round(($finished-$started)/1e6,2),
                    ],JSON_THROW_ON_ERROR).PHP_EOL);
                }
                self::assertEquals($generation,$generations->find($generation->id));
                foreach ($generation->outputs as $slot=>$output) {
                    $stream = $documentService->openRead($output->id);
                    try {
                        $bytes = stream_get_contents($stream);
                        self::assertSame($output->sha256,hash('sha256',$bytes));
                        $image = imagecreatefromstring($bytes);
                        self::assertInstanceOf(\GdImage::class,$image);
                        self::assertSame($report->plan->variants[$slot]['width'],imagesx($image));
                        self::assertSame($report->plan->variants[$slot]['height'],imagesy($image));
                    } finally {
                        fclose($stream);
                    }
                }
            }
            $originalStream = $documentService->openRead($original->id);
            try {
                self::assertSame($original->sha256,hash('sha256',stream_get_contents($originalStream)));
            } finally {
                fclose($originalStream);
            }
            self::assertSame(5,(int)$connection->fetchOne('SELECT COUNT(*) FROM symsvel_documents'));
            self::assertSame([],glob($this->root.'/public/*'));
            self::assertSame([],$generations->pendingIds());
            self::assertSame([],glob($this->root.'/system/documents-image-work-*'));
        } finally {
            DatabaseFixture::close($connection);
        }
    }

    public function testServerRetainedConfirmationAndUninterruptedImport(): void
    {
        $connection = DatabaseFixture::connect();
        try {
            DatabaseFixture::migrate($connection);
            $documents = new \SymSvel\Module\Documents\Persistence\DocumentRepository($connection);
            $generations = new \SymSvel\Module\Documents\Persistence\ImageGenerationRepository($connection);
            $storage = new \SymSvel\Module\Documents\Storage\LocalStorageOperator($this->root);
            $documentService = new \SymSvel\Module\Documents\DocumentService(
                $documents,$storage,new \SymSvel\Module\Documents\Storage\StorageUrlResolver('',backendOrigin:'https://example.test'),
            );
            $source = $this->source();
            try {
                $uploadPolicy = new UploadPolicy(1048576,['image/png'=>'png']);
                $original = $documentService->store($source->stream(),'fixture.png',\SymSvel\Module\Documents\DocumentVisibility::PRIVATE,$uploadPolicy);
                $other = $documentService->store($source->stream(),'fixture.png',\SymSvel\Module\Documents\DocumentVisibility::PRIVATE,$uploadPolicy);
            } finally {
                $source->close();
            }
            $client = new ImageWorkerClient(
                $this->root,new ImageDecodeBudget(4_000_000,128*1024*1024),
                new LinuxImageWorkerLimits(768*1024*1024,15,25,16*1024*1024),1048576,30,PHP_BINARY,
            );
            $service = new ImageGenerationService($documents,$storage,$client,new ImageGenerationWriter($documents,$generations,$storage));
            $policy = new ImagePolicy();
            $galleryId = str_repeat('c',32);
            $coverId = str_repeat('d',32);
            $warning = $service->begin($original->id,$policy,self::REVISION,ImageUsage::Gallery,generationId:$galleryId);
            self::assertInstanceOf(ImageImportConfirmation::class,$warning);
            self::assertSame(['modal'],$warning->insufficient);
            $receipt = ImageImportConfirmation::decode($warning->encode());
            self::assertEquals($warning,$receipt);
            self::assertSame(2,(int)$connection->fetchOne('SELECT COUNT(*) FROM symsvel_documents'));
            self::assertSame(0,(int)$connection->fetchOne('SELECT COUNT(*) FROM symsvel_image_generations'));
            foreach ([
                [$original->id,self::REVISION,ImageUsage::Gallery,false,'documents.upload.image_confirmation_required'],
                [$original->id,str_repeat('b',64),ImageUsage::Gallery,true,'documents.upload.image_preflight_changed'],
                [$other->id,self::REVISION,ImageUsage::Gallery,true,'documents.upload.image_preflight_changed'],
                [$original->id,self::REVISION,ImageUsage::Cover,true,'documents.upload.image_preflight_changed'],
            ] as [$id,$revision,$usage,$confirmed,$key]) {
                try {
                    $service->confirm($id,$policy,$revision,$usage,$receipt,$confirmed);
                    self::fail('Expected confirmation refusal.');
                } catch (\DomainException $error) {
                    self::assertSame($key,$error->getMessage());
                }
            }
            self::assertSame(0,(int)$connection->fetchOne('SELECT COUNT(*) FROM symsvel_image_generations'));
            self::assertSame([],glob($this->root.'/system/documents-image-work-*'));
            $gallery = $service->confirm($original->id,$policy,self::REVISION,ImageUsage::Gallery,$receipt,true,generationId:$galleryId);
            self::assertSame($galleryId,$gallery->id);
            self::assertTrue($gallery->confirmed);
            self::assertSame(['thumbnail','list','cover'],array_keys($gallery->outputs));
            self::assertEquals($original,$gallery->document('modal'));
            self::assertEquals($gallery,$generations->find($gallery->id));

            // Derivatives may be read as documents, never as new sources.
            (new ImageProcessingLock($this->root))->run(function () use ($service,$gallery,$policy): void {
                $this->reject(fn ()=>$service->preflight($gallery->outputs['thumbnail']->id,$policy,self::REVISION,ImageUsage::Cover),
                    'documents.lifecycle.not_found');
                $this->reject(fn ()=>$service->begin($gallery->outputs['thumbnail']->id,$policy,self::REVISION,ImageUsage::Cover),
                    'documents.lifecycle.not_found');
            });

            // The attempt ID is already recorded; do not invoke the worker
            // again or adopt an unrelated result. Hold the worker lock to
            // prove that rejection happens before another process runs.
            (new ImageProcessingLock($this->root))->run(function () use ($service,$original,$policy,$receipt,$galleryId): void {
                $this->reject(fn ()=>$service->confirm($original->id,$policy,self::REVISION,ImageUsage::Gallery,$receipt,true,generationId:$galleryId),
                    'documents.lifecycle.recovery_conflict');
                $this->reject(fn ()=>$service->begin($original->id,$policy,self::REVISION,ImageUsage::Cover,generationId:$galleryId),
                    'documents.lifecycle.recovery_conflict');
                try {
                    $service->begin($original->id,$policy,self::REVISION,ImageUsage::Cover,generationId:'invalid');
                    self::fail('Expected invalid attempt ID.');
                } catch (\InvalidArgumentException $error) {
                    self::assertSame('documents.metadata.invalid',$error->getMessage());
                }
            });
            $cover = $service->begin($original->id,$policy,self::REVISION,ImageUsage::Cover,generationId:$coverId);
            self::assertInstanceOf(ImageGeneration::class,$cover);
            self::assertSame($coverId,$cover->id);
            self::assertFalse($cover->confirmed);
            self::assertSame(['cover'],array_keys($cover->outputs));
            self::assertEquals($cover,$generations->find($cover->id));
            self::assertSame(6,(int)$connection->fetchOne('SELECT COUNT(*) FROM symsvel_documents'));
            self::assertSame(2,(int)$connection->fetchOne('SELECT COUNT(*) FROM symsvel_image_generations'));
            self::assertSame([],glob($this->root.'/public/*'));
            self::assertSame([],glob($this->root.'/system/documents-image-work-*'));
        } finally {
            DatabaseFixture::close($connection);
        }
    }

    public function testDeploymentFactoryCreatesRealWorkerWithoutImplicitLimits(): void
    {
        // Explicit CI qualification values only, not production defaults.
        $configuration = [
            'maxPixels'=>'4000000','maxWorkingBytes'=>'134217728',
            'maxOutputBytes'=>'1048576','addressSpaceBytes'=>'805306368',
            'cpuSeconds'=>'15','wallSeconds'=>'25','fileBytes'=>'16777216','timeoutSeconds'=>'30',
        ];
        $worker = ImageWorkerClientFactory::create($this->root,$configuration);
        $worker->qualify();
        $source = $this->source();
        try {
            $report = $worker->preflight($source,new ImagePolicy(),self::REVISION,ImageUsage::Cover);
            self::assertSame(3840,$report->width);
            self::assertSame(960,$report->height);
        } finally {
            $source->close();
        }
        self::assertSame([],glob($this->root.'/system/documents-image-work-*'));
    }

    public function testStaticProjectionPublishesOnlyExactGeneratedBytesAfterExplicitClaim(): void
    {
        $connection = DatabaseFixture::connect();
        try {
            DatabaseFixture::migrate($connection);
            $documents = new \SymSvel\Module\Documents\Persistence\DocumentRepository($connection);
            $generations = new \SymSvel\Module\Documents\Persistence\ImageGenerationRepository($connection);
            $projections = new \SymSvel\Module\Documents\Persistence\ImagePublicProjectionRepository($connection);
            $storage = new \SymSvel\Module\Documents\Storage\LocalStorageOperator($this->root);
            $documentService = new \SymSvel\Module\Documents\DocumentService(
                $documents,$storage,new \SymSvel\Module\Documents\Storage\StorageUrlResolver('https://cdn.example.test/media'),
            );
            $source = $this->source();
            try {
                $original = $documentService->store($source->stream(),'private-name.png',
                    \SymSvel\Module\Documents\DocumentVisibility::PRIVATE,new UploadPolicy(1048576,['image/png'=>'png']));
            } finally { $source->close(); }
            $client = new ImageWorkerClient($this->root,new ImageDecodeBudget(4_000_000,128*1024*1024),
                new LinuxImageWorkerLimits(768*1024*1024,15,25,16*1024*1024),1048576,30,PHP_BINARY);
            $service = new ImageGenerationService($documents,$storage,$client,new ImageGenerationWriter($documents,$generations,$storage));
            $policy = new ImagePolicy();
            $warning = $service->begin($original->id,$policy,self::REVISION,ImageUsage::Gallery);
            $generation = $service->confirm($original->id,$policy,self::REVISION,ImageUsage::Gallery,$warning,true);
            $publisher = new \SymSvel\Module\Documents\Image\ImagePublicProjectionService($documents,$generations,$projections,$storage);
            $id = str_repeat('e',32);
            try {
                $publisher->prepare($generation->id,'modal',str_repeat('f',32));
                self::fail('Original reference must not be copied publicly.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame('documents.metadata.invalid',$error->getMessage());
            }
            $projection = $publisher->prepare($generation->id,'thumbnail',$id);
            self::assertEquals($projection,$projections->findPrepared($id));
            self::assertNull($documents->find($id));
            self::assertSame([$id],$projections->incompleteIds());
            self::assertSame([],glob($this->root.'/public/*'));
            self::assertSame('image-projections/'.$id.'.png',$projection->document->storageKey);
            $this->reject(fn ()=>$documents->markReady($id),'documents.lifecycle.recovery_conflict');
            $this->reject(fn ()=>$documents->discardPending($projection->document),'documents.lifecycle.recovery_conflict');
            try {
                $generations->retireReady($generation);
                self::fail('Projection must protect its source generation.');
            } catch (\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException) {
                self::assertEquals($generation,$generations->find($generation->id));
            }
            // In production the consumer must first establish committed
            // publication authority and hold exclusive publication ownership.
            self::assertEquals($projection,$publisher->publishAuthorized($id));
            self::assertEquals($projection,$projections->find($id));
            self::assertSame([], $projections->incompleteIds());
            self::assertSame('https://cdn.example.test/media/image-projections/'.$id.'.png',$documentService->publicUrl($id));
            self::assertSame($projection->source->sha256,hash_file('sha256',$this->root.'/public/'.$projection->document->storageKey));
            self::assertSame($original->sha256,hash_file('sha256',$this->root.'/private/'.$original->storageKey));
            $this->reject(fn ()=>$publisher->publishAuthorized($id),'documents.lifecycle.recovery_conflict');

            // Generic deletion/recovery must never bypass the owner's
            // projection-specific withdrawal and acknowledgement protocol.
            $integrity = new \SymSvel\Module\Documents\Recovery\DocumentRecovery($documents,$storage);
            $this->reject(fn ()=>$documents->requestDeletion($id),'documents.lifecycle.recovery_conflict');
            self::assertEquals($projection,$projections->find($id));
            $intent = $connection->transactional(fn ()=>$projections->requestWithdrawalInTransaction($projection));
            self::assertFileExists($this->root.'/public/'.$projection->document->storageKey);
            $this->reject(fn ()=>$integrity->resumeDeletion($id),'documents.lifecycle.recovery_conflict');
            $this->reject(fn ()=>$documents->completeDeletionIntent($intent),'documents.lifecycle.recovery_conflict');
            self::assertFileExists($this->root.'/public/'.$projection->document->storageKey);
            self::assertEquals($intent,$documents->findDeletion($id));
            $publisher->deleteWithdrawnBytes($intent);
            $this->reject(fn ()=>$integrity->acknowledgeConfirmedMissingDeletion($id),'documents.lifecycle.recovery_conflict');
            self::assertEquals($intent,$documents->findDeletion($id));
            $connection->transactional(fn ()=>$documents->completePublicProjectionDeletionInTransaction($intent));
            self::assertFileDoesNotExist($this->root.'/public/'.$projection->document->storageKey);
            self::assertEquals($generation,$generations->find($generation->id));
            self::assertSame($projection->source->sha256,hash_file('sha256',$this->root.'/private/'.$projection->source->storageKey));

            // Corrupt a different private derivative. No public file may
            // appear even though the publication claim has been committed.
            $next = $publisher->prepare($generation->id,'list',str_repeat('f',32));
            $path = $this->root.'/private/'.$next->source->storageKey;
            $bytes = file_get_contents($path);
            $bytes[strlen($bytes)-1] = chr(ord($bytes[strlen($bytes)-1]) ^ 1);
            file_put_contents($path,$bytes);
            $this->reject(fn ()=>$publisher->publishAuthorized($next->document->id),'documents.lifecycle.integrity');
            self::assertEquals($next,$projections->findPublishing($next->document->id));
            self::assertNull($documents->find($next->document->id));
            self::assertFileDoesNotExist($this->root.'/public/'.$next->document->storageKey);
            $this->reject(fn ()=>$publisher->publishAuthorized($next->document->id),'documents.lifecycle.recovery_conflict');
        } finally {
            DatabaseFixture::close($connection);
        }
    }

    public function testOriginalSizeSlotsShareOneDurablePublicProjection(): void
    {
        $connection = DatabaseFixture::connect();
        try {
            DatabaseFixture::migrate($connection);
            $documents = new \SymSvel\Module\Documents\Persistence\DocumentRepository($connection);
            $generations = new \SymSvel\Module\Documents\Persistence\ImageGenerationRepository($connection);
            $projections = new \SymSvel\Module\Documents\Persistence\ImagePublicProjectionRepository($connection);
            $storage = new \SymSvel\Module\Documents\Storage\LocalStorageOperator($this->root);
            $service = new \SymSvel\Module\Documents\DocumentService(
                $documents,$storage,new \SymSvel\Module\Documents\Storage\StorageUrlResolver('https://cdn.example.test/media'),
            );
            $source = $this->source();
            try {
                $original = $service->store($source->stream(),'private-name.png',
                    \SymSvel\Module\Documents\DocumentVisibility::PRIVATE,new UploadPolicy(1048576,['image/png'=>'png']));
            } finally { $source->close(); }
            $client = new ImageWorkerClient($this->root,new ImageDecodeBudget(4_000_000,128*1024*1024),
                new LinuxImageWorkerLimits(768*1024*1024,15,25,16*1024*1024),1048576,30,PHP_BINARY);
            $encoder = new ImageGenerationService($documents,$storage,$client,new ImageGenerationWriter($documents,$generations,$storage));
            $policy = new ImagePolicy(presets:array_fill_keys(ImagePolicy::PRESETS,['width'=>4000,'height'=>1000,'active'=>true]));
            $receipt = $encoder->begin($original->id,$policy,self::REVISION,ImageUsage::Gallery);
            $generation = $encoder->confirm($original->id,$policy,self::REVISION,ImageUsage::Gallery,$receipt,true);
            self::assertSame([],$generation->outputs);
            $publisher = new \SymSvel\Module\Documents\Image\ImagePublicProjectionService($documents,$generations,$projections,$storage);
            $id = str_repeat('c',32);
            $projection = $publisher->publishOriginalAuthorized($generation->id,$id,$encoder);
            self::assertTrue($projection->reencodedOriginal);
            self::assertSame('thumbnail',$projection->slot);
            self::assertEquals($original,$projection->source);
            self::assertEquals($projection,$projections->find($id));
            foreach (ImagePolicy::PRESETS as $slot) {
                self::assertSame($id,$projections->projectionIdForSlot($generation,$slot));
            }
            self::assertSame(2,(int)$connection->fetchOne('SELECT COUNT(*) FROM symsvel_documents'));
            self::assertSame(1,count(glob($this->root.'/public/image-projections/*')));
            self::assertSame('https://cdn.example.test/media/image-projections/'.$id.'.png',$service->publicUrl($id));
            $raster = imagecreatefrompng($this->root.'/public/'.$projection->document->storageKey);
            self::assertSame(3840,imagesx($raster));
            self::assertSame(960,imagesy($raster));
            $this->reject(fn ()=>$publisher->publishOriginalAuthorized($generation->id,str_repeat('d',32),$encoder),'documents.lifecycle.recovery_conflict');
            self::assertSame($original->sha256,hash_file('sha256',$this->root.'/private/'.$original->storageKey));

            $intent = $connection->transactional(fn ()=>$projections->requestWithdrawalInTransaction($projection));
            $publisher->deleteWithdrawnBytes($intent);
            $connection->transactional(fn ()=>$documents->completePublicProjectionDeletionInTransaction($intent));
            self::assertSame(1,(int)$connection->fetchOne('SELECT COUNT(*) FROM symsvel_documents'));
            self::assertSame([],glob($this->root.'/public/image-projections/*'));

            // Simulate process interruption after reservation, before the
            // temporary snapshot could be published. Never copy raw original.
            $snapshot = $encoder->preparePublicOriginal($generation);
            try {
                $pending = \SymSvel\Module\Documents\Image\ImagePublicProjection::prepareReencodedOriginal($generation,str_repeat('e',32),$snapshot);
                $projections->reserve($pending);
                $this->reject(fn ()=>$publisher->publishAuthorized($pending->document->id),'documents.lifecycle.recovery_conflict');
                self::assertEquals($pending,$projections->findPrepared($pending->document->id));
                self::assertSame([],glob($this->root.'/public/image-projections/*'));
                // Simulate publication link with the exact worker snapshot
                // before metadata promotion, then adopt verified bytes.
                $projections->claim($pending);
                $storage->write(\SymSvel\Module\Documents\Storage\StorageSpace::PUBLIC,$pending->document->storageKey,$snapshot->stream());
            } finally { $snapshot->close(); }
            $recovery = new \SymSvel\Module\Documents\Recovery\ImagePublicProjectionRecovery($documents,$projections,
                new \SymSvel\Module\Documents\Recovery\DocumentRecovery($documents,$storage));
            $recovery->recoverAuthorizedCreation($pending->document->id);
            self::assertEquals($pending,$projections->find($pending->document->id));
            self::assertSame($original->sha256,hash_file('sha256',$this->root.'/private/'.$original->storageKey));
            self::assertSame([],glob($this->root.'/system/documents-image-work-*'));
        } finally {
            DatabaseFixture::close($connection);
        }
    }

    public function testPublicOriginalWorkerReencodesOnceAndKeepsPrivateSource(): void
    {
        $client = new ImageWorkerClient($this->root,new ImageDecodeBudget(4_000_000,128*1024*1024),
            new LinuxImageWorkerLimits(768*1024*1024,15,25,16*1024*1024),1048576,30,PHP_BINARY);
        $source = $this->source();
        try {
            // Normal cover has no original reference at these dimensions.
            try {
                $client->encodePublicOriginal($source,new ImagePolicy(),self::REVISION,ImageUsage::Cover,3840,960,false);
                self::fail('Generated-only plan cannot request original representation.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame('documents.upload.invalid_image_policy',$error->getMessage());
            }
            // Gallery has a confirmed original modal. Alpha and dimensions
            // are retained, without exposing original bytes or paths.
            try {
                $client->encodePublicOriginal($source,new ImagePolicy(),self::REVISION,ImageUsage::Gallery,3840,960,false);
                self::fail('Historical confirmation is required.');
            } catch (\DomainException $error) {
                self::assertSame('documents.upload.image_confirmation_required',$error->getMessage());
            }
            $output = $client->encodePublicOriginal($source,new ImagePolicy(),self::REVISION,ImageUsage::Gallery,3840,960,true);
            try {
                $raster = imagecreatefromstring(stream_get_contents($output->stream()));
                self::assertSame(3840,imagesx($raster));
                self::assertSame(960,imagesy($raster));
                self::assertSame(80,imagecolorsforindex($raster,imagecolorat($raster,0,0))['alpha']);
                self::assertSame('image/png',$output->mimeType);
                self::assertSame($source->sha256,hash('sha256',stream_get_contents($source->stream())));
            } finally { $output->close(); }
            try {
                $client->encodePublicOriginal($source,new ImagePolicy(),self::REVISION,ImageUsage::Gallery,3840,959,true);
                self::fail('Mismatched historical geometry must be rejected.');
            } catch (ImageWorkerRejected $error) {
                self::assertSame(ImageWorkerRejection::PreflightChanged,$error->reason);
            }
            $limited = new ImageWorkerClient($this->root,new ImageDecodeBudget(4_000_000,128*1024*1024),
                new LinuxImageWorkerLimits(768*1024*1024,15,25,16*1024*1024),1,30,PHP_BINARY);
            try {
                $limited->encodePublicOriginal($source,new ImagePolicy(),self::REVISION,ImageUsage::Gallery,3840,960,true);
                self::fail('Original-size output must obey the output ceiling.');
            } catch (ImageWorkerRejected $error) {
                self::assertSame(ImageWorkerRejection::VariantTooLarge,$error->reason);
            }
        } finally { $source->close(); }

        // JPEG COM is accepted by the existing still/orientation admission.
        // Verify a fresh encoding does not carry the original comment.
        $raster = imagecreatetruecolor(64,32);
        $stream = tmpfile();
        try {
            self::assertTrue(imagejpeg($raster,$stream,90));
            rewind($stream);
            $jpeg = stream_get_contents($stream);
            $marker = 'private-fixture-comment-'.bin2hex(random_bytes(8));
            $jpeg = substr($jpeg,0,2)."\xFF\xFE".pack('n',strlen($marker)+2).$marker.substr($jpeg,2);
            ftruncate($stream,0);
            rewind($stream);
            fwrite($stream,$jpeg);
            rewind($stream);
            $source = (new UploadPreparer())->prepareStream($stream,'private.jpg',new UploadPolicy(1048576,['image/jpeg'=>'jpeg']));
        } finally { fclose($stream); }
        try {
            $output = $client->encodePublicOriginal($source,new ImagePolicy(),self::REVISION,ImageUsage::Cover,64,32,false);
            try {
                $bytes = stream_get_contents($output->stream());
                self::assertStringNotContainsString($marker,$bytes);
                self::assertStringContainsString($marker,stream_get_contents($source->stream()));
                self::assertNotSame($source->sha256,$output->sha256);
                $decoded = imagecreatefromstring($bytes);
                self::assertSame(64,imagesx($decoded));
                self::assertSame(32,imagesy($decoded));
            } finally { $output->close(); }
        } finally { $source->close(); }
        self::assertSame([],glob($this->root.'/public/*'));
        self::assertSame([],glob($this->root.'/private/*'));
        self::assertSame([],glob($this->root.'/system/documents-image-work-*'));
    }

    public static function privateMetadataCases(): iterable
    {
        yield 'GIF comment' => ['gif', 'comment', true];
        yield 'PNG timestamp' => ['png', 'time', true];
        yield 'PNG text' => ['png', 'text', false];
        yield 'PNG capture EXIF and XMP' => ['png', 'capture', true];
        yield 'PNG capture with ambiguous XMP orientation' => ['png', 'capture-oriented', false];
        yield 'WebP XMP' => ['webp', 'xmp', false];
        yield 'AVIF free box' => ['avif', 'free', true];
        yield 'AVIF UUID box' => ['avif', 'uuid', false];
    }

    #[DataProvider('privateMetadataCases')]
    public function testRealWorkerDiscardsAdmittedMetadataOrRefusesUnqualifiedContainers(
        string $codec, string $kind, bool $admitted,
    ): void {
        $mime = 'image/'.$codec;
        $capability = (new GdCapabilities())->inventory()[$mime];
        if (!$capability['decode'] || !$capability['encode']) {
            if ($codec !== 'avif' && getenv('SYMSVEL_DOCUMENTS_QUALIFY_GD') === '1') {
                self::fail('Required GD codec missing.');
            }
            self::markTestSkipped('GD codec unavailable.');
        }

        $image = $codec === 'gif' ? imagecreate(64,32) : imagecreatetruecolor(64,32);
        self::assertInstanceOf(\GdImage::class,$image);
        imagefill($image,0,0,imagecolorallocate($image,40,100,200));
        $stream = tmpfile();
        self::assertIsResource($stream);
        try {
            $encoder = 'image'.$codec;
            self::assertTrue($encoder($image,$stream));
            rewind($stream);
            $encoded = stream_get_contents($stream);
            self::assertIsString($encoded);
            $marker = 'private-metadata-'.bin2hex(random_bytes(8));
            // Use only conforming container framing. No metadata-parser
            // bypass, no arbitrary append outside a declared container.
            if ($codec === 'gif') {
                self::assertSame("\x3B",substr($encoded,-1));
                $encoded = substr($encoded,0,-1)."\x21\xFE".chr(strlen($marker)).$marker."\0\x3B";
            } elseif ($codec === 'png') {
                self::assertSame('IEND',substr($encoded,-8,4));
                if ($kind === 'time') {
                    // A valid tIME timestamp, deliberately distinct from
                    // the current encode time. Check the complete chunk.
                    $payload = pack('nCCCCC',1997,9,23,11,42,17);
                    $chunk = 'tIME'.$payload;
                    $marker = pack('N',strlen($payload)).$chunk.hash('crc32b',$chunk,true);
                    $encoded = substr($encoded,0,-12).$marker.substr($encoded,-12);
                } elseif ($kind === 'capture' || $kind === 'capture-oriented') {
                    $exif = PngCaptureFixture::exif(64, 32, $marker);
                    $xmp = PngCaptureFixture::xmp(64, 32, $marker);
                    if ($kind === 'capture-oriented') {
                        $xmp = str_replace('</rdf:Description>', '<exif:Orientation>6</exif:Orientation></rdf:Description>', $xmp);
                    }
                    $encoded = substr($encoded, 0, 33).PngCaptureFixture::chunk('eXIf', $exif)
                        .PngCaptureFixture::chunk('iTXt', $xmp).substr($encoded, 33);
                } else {
                    $payload = "Comment\0".$marker;
                    $chunk = 'tEXt'.$payload;
                    $encoded = substr($encoded,0,-12).pack('N',strlen($payload)).$chunk
                        .hash('crc32b',$chunk,true).substr($encoded,-12);
                }
            } elseif ($codec === 'webp') {
                self::assertSame('RIFF',substr($encoded,0,4));
                self::assertSame('WEBP',substr($encoded,8,4));
                $chunks = substr($encoded,12);
                if (substr($chunks,0,4) === 'VP8X') {
                    self::assertSame(10,unpack('V',substr($chunks,4,4))[1]);
                    $chunks[8] = chr(ord($chunks[8]) | 0x04); // XMP-present flag
                } else {
                    // Extended header, opaque 64x32 canvas, XMP-present flag.
                    $chunks = 'VP8X'.pack('V',10)."\x04\0\0\0\x3F\0\0\x1F\0\0".$chunks;
                }
                $xmp = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
                    .'<rdf:Description xmlns:dc="http://purl.org/dc/elements/1.1/" dc:description="'.$marker.'"/>'
                    .'</rdf:RDF></x:xmpmeta>';
                $chunks .= 'XMP '.pack('V',strlen($xmp)).$xmp.(strlen($xmp) % 2 ? "\0" : '');
                $encoded = 'RIFF'.pack('V',4+strlen($chunks)).'WEBP'.$chunks;
            } else {
                // Appending a sized box preserves every existing item extent.
                // A free box is neutral; a private UUID box is unqualified.
                $payload = $kind === 'free' ? $marker : random_bytes(16).$marker;
                $encoded .= pack('N',8+strlen($payload)).$kind.$payload;
            }
            self::assertStringContainsString($marker,$encoded);
            self::assertTrue(ftruncate($stream,0));
            rewind($stream);
            self::assertSame(strlen($encoded),fwrite($stream,$encoded));
            rewind($stream);
            $source = (new UploadPreparer())->prepareStream($stream,'private.'.$codec,new UploadPolicy(1048576,[$mime=>$codec]));
        } finally { fclose($stream); }

        $client = new ImageWorkerClient($this->root,new ImageDecodeBudget(4_000_000,128*1024*1024),
            new LinuxImageWorkerLimits(768*1024*1024,15,25,16*1024*1024),1048576,30,PHP_BINARY);
        try {
            if ($admitted) {
                $policy = new ImagePolicy(coverMaxWidth:32);
                $report = $client->preflight($source,$policy,self::REVISION,ImageUsage::Cover);
                $variants = $client->generate($source,$policy,self::REVISION,ImageUsage::Cover,$report,false);
                try {
                    self::assertSame(['cover'],array_keys($variants));
                    $this->assertPrivateMetadataAbsent($variants['cover'],$codec,$marker,32,16);
                } finally {
                    foreach ($variants as $variant) { $variant->close(); }
                }
                $original = $client->encodePublicOriginal($source,new ImagePolicy(),self::REVISION,ImageUsage::Cover,64,32,false);
                try {
                    $this->assertPrivateMetadataAbsent($original,$codec,$marker,64,32);
                    self::assertNotSame($source->sha256,$original->sha256);
                } finally { $original->close(); }
            } else {
                // Refuse ambiguous orientation both at admission and when
                // re-encoding a historically retained original-size plan.
                foreach ([
                    fn () => $client->preflight($source,new ImagePolicy(),self::REVISION,ImageUsage::Cover),
                    fn () => $client->encodePublicOriginal($source,new ImagePolicy(),self::REVISION,ImageUsage::Cover,64,32,false),
                ] as $attempt) {
                    try {
                        $unexpected = $attempt();
                        if ($unexpected instanceof PreparedUpload) { $unexpected->close(); }
                        self::fail('Unqualified metadata must not produce an output.');
                    } catch (ImageWorkerRejected $error) {
                        self::assertSame(ImageWorkerRejection::Orientation,$error->reason);
                    }
                }
            }
            self::assertSame($encoded,stream_get_contents($source->stream()));
            self::assertSame(hash('sha256',$encoded),$source->sha256);
            self::assertSame([],glob($this->root.'/public/*'));
            self::assertSame([],glob($this->root.'/private/*'));
            self::assertSame([],glob($this->root.'/system/documents-image-work-*'));
        } finally { $source->close(); }
    }

    private function assertPrivateMetadataAbsent(PreparedUpload $output,string $codec,string $marker,int $width,int $height): void
    {
        $bytes = stream_get_contents($output->stream());
        self::assertIsString($bytes);
        self::assertStringNotContainsString($marker,$bytes);
        self::assertSame('image/'.($codec === 'gif' ? 'png' : $codec),$output->mimeType);
        self::assertSame($output->sha256,hash('sha256',$bytes));
        $image = imagecreatefromstring($bytes);
        self::assertInstanceOf(\GdImage::class,$image);
        self::assertSame($width,imagesx($image));
        self::assertSame($height,imagesy($image));
    }

    private function source(): PreparedUpload
    {
        $image = imagecreatetruecolor(3840,960);
        imagealphablending($image,false);
        imagesavealpha($image,true);
        imagefill($image,0,0,imagecolorallocatealpha($image,30,70,120,80));
        imagefilledrectangle($image,1920,0,3839,959,imagecolorallocatealpha($image,120,70,30,0));
        $stream = tmpfile();
        try {
            self::assertTrue(imagepng($image,$stream));
            unset($image);
            rewind($stream);
            return (new UploadPreparer())->prepareStream($stream,'fixture.png',new UploadPolicy(1048576,['image/png'=>'png']));
        } finally {
            fclose($stream);
        }
    }

    private function reject(callable $work, string $key): void
    {
        try {
            $work();
            self::fail('Expected worker rejection.');
        } catch (\RuntimeException $error) {
            self::assertSame($key,$error->getMessage());
        }
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            unlink($path);
            return;
        }
        foreach (new \FilesystemIterator($path,\FilesystemIterator::SKIP_DOTS) as $entry) {
            $this->removeTree($entry->getPathname());
        }
        rmdir($path);
    }
}
