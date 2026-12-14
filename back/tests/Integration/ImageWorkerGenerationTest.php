<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Integration;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\ImageImportPlan;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImagePolicyCodec;
use SymSvel\Module\Documents\Image\ImageProcessingLock;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Image\ImageWorkerSupervisor;
use SymSvel\Module\Documents\Image\ImageWorkerWorkspace;
use SymSvel\Module\Documents\Upload\PreparedUpload;
use SymSvel\Module\Documents\Upload\UploadPreparer;
use SymSvel\Module\Documents\UploadPolicy;

final class ImageWorkerGenerationTest extends TestCase
{
    private string $root;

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
                [ImageUsage::Gallery, false, 1048576],
                [ImageUsage::Cover, false, 1],
            ] as [$usage,$confirmed,$limit]) {
                $workspace = ImageWorkerWorkspace::stage($this->root, $source, $policy->maxBytes);
                $this->reject(fn () => $this->runWorker($workspace,$source,$policy,$usage,$confirmed,$limit), 'documents.upload.image_worker_failed');
                self::assertSame(['.','..','source.bin'], scandir($workspace->directory()));
                $workspace->cleanup();
            }

            $workspace = ImageWorkerWorkspace::stage($this->root, $source, $policy->maxBytes);
            (new ImageProcessingLock($this->root))->run(function () use ($workspace,$source,$policy): void {
                $this->reject(fn () => $this->runWorker($workspace,$source,$policy,ImageUsage::Cover,false,1048576), 'documents.upload.image_processing_busy');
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
        $workspace = ImageWorkerWorkspace::stage($this->root, $source, $policy->maxBytes);
        $this->runWorker($workspace,$source,$policy,$usage,$confirmed,1048576);
        $reportPath = $workspace->directory().'/qa-result.json';
        $json = file_get_contents($reportPath, false, null, 0, 4097);
        self::assertIsString($json);
        self::assertLessThanOrEqual(4096, strlen($json));
        $report = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        // Independent expected plan from known, synthetic source geometry.
        $expected = ImageImportPlan::forImage($policy, 3840, 960, $source->size, usage:$usage);
        self::assertSame($usage->value, $report['usage']);
        self::assertSame($expected->variants, $report['variants']);
        self::assertSame($expected->insufficient, $report['insufficient']);
        self::assertSame($expectedSlots, array_keys($report['outputs']));
        $files = ['.','..','source.bin','qa-result.json'];
        foreach ($expectedSlots as $slot) {
            $files[] = $slot.'.bin';
        }
        sort($files, SORT_STRING);
        self::assertSame($files, scandir($workspace->directory()));
        $collected = [];
        try {
            foreach ($report['outputs'] as $slot => $metadata) {
                self::assertSame('image/png',$metadata['mime']);
                $collected[$slot] = $workspace->collect($slot,$metadata['size'],$metadata['sha256'],new UploadPolicy(1048576,['image/png'=>'png']));
            }
            // QA report is not an allowed production workspace node. Remove
            // this test-only file after confirmed child exit, then use native
            // explicit cleanup for the source and variant slots.
            self::assertSame($source->sha256,hash_file('sha256',$workspace->sourcePath()));
            self::assertTrue(unlink($reportPath));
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

    private function runWorker(ImageWorkerWorkspace $workspace, PreparedUpload $source, ImagePolicy $policy, ImageUsage $usage, bool $confirmed, int $limit): void
    {
        $supervisor = new ImageWorkerSupervisor(PHP_BINARY, dirname(__DIR__).'/Fixtures/image-worker-generation.php', 30);
        $supervisor->run([$this->root,$workspace->directory(),ImagePolicyCodec::encode($policy),$usage->value,$confirmed?'1':'0',$source->sha256,(string)$limit]);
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
