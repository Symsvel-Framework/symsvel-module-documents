<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\ImageWorkerWorkspace;
use SymSvel\Module\Documents\Image\ImageWorkerManifest;
use SymSvel\Module\Documents\Image\ImageImportPlan;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImageUsage;
use SymSvel\Module\Documents\Upload\PreparedUpload;
use SymSvel\Module\Documents\Upload\UploadPreparer;
use SymSvel\Module\Documents\UploadPolicy;

final class ImageWorkerWorkspaceTest extends TestCase
{
    private string $root;
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAMAAAACCAIAAAASFvFNAAAAEElEQVR4nGP8zwAFTDAGAwATKQED8NgHhAAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Linux workspace prototype.');
        }
        $this->root = sys_get_temp_dir().'/symsvel-image-workspace-'.bin2hex(random_bytes(16));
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

    public function testStagingUsesNativeStorageAndCollectedSnapshotSurvivesCleanup(): void
    {
        $source = $this->source();
        $bytes = base64_decode(self::PNG, true);
        $workspace = ImageWorkerWorkspace::stage($this->root, $source, 1024);
        $other = ImageWorkerWorkspace::stage($this->root, $source, 1024);
        self::assertNotSame($workspace->directory(), $other->directory());
        self::assertStringStartsWith($this->root.'/system/documents-image-work-', $workspace->directory());
        self::assertSame($bytes, file_get_contents($workspace->sourcePath()));
        self::assertSame(0600, fileperms($workspace->sourcePath()) & 0777);
        self::assertSame(0700, fileperms($workspace->directory()) & 0777);
        $this->writeOutput($workspace, 'thumbnail', $bytes);
        $result = $workspace->collect('thumbnail', strlen($bytes), hash('sha256', $bytes), $this->policy());
        $path = $workspace->directory();
        $workspace->cleanup();
        self::assertDirectoryDoesNotExist($path);
        self::assertSame($bytes, stream_get_contents($result->stream()));
        self::assertSame($source->sha256, $result->sha256);
        self::assertSame($bytes, stream_get_contents($source->stream()));
        self::assertSame([], glob($this->root.'/public/*'));
        self::assertSame([], glob($this->root.'/private/*'));
        self::assertFileExists($other->sourcePath());
        $other->cleanup();
        $source->close();
        $result->close();
    }

    public function testInvalidSourceAndIncorrectResultsNeverBecomeSnapshots(): void
    {
        $source = $this->source();
        $bytes = base64_decode(self::PNG, true);
        $this->reject(fn () => ImageWorkerWorkspace::stage($this->root, $source, 1),
            'documents.upload.image_worker_result_invalid');
        $workspace = ImageWorkerWorkspace::stage($this->root, $source, 1024);
        $this->reject(fn () => $workspace->outputPath('../private/file'), 'documents.upload.image_worker_result_invalid');
        $this->writeOutput($workspace, 'list', $bytes);
        $this->reject(fn () => $workspace->collect('list', strlen($bytes)+1, hash('sha256', $bytes), $this->policy()),
            'documents.upload.image_worker_result_invalid');
        $this->reject(fn () => $workspace->collect('list', strlen($bytes), str_repeat('0',64), $this->policy()),
            'documents.upload.image_worker_result_invalid');
        $this->reject(fn () => $workspace->collect('list', strlen($bytes), hash('sha256',$bytes), new UploadPolicy(1, ['image/png'=>'png'])),
            'documents.upload.image_worker_result_invalid');
        $this->reject(fn () => $workspace->collect('list', strlen($bytes), hash('sha256',$bytes), new UploadPolicy(1024, ['image/jpeg'=>'jpg'])),
            'documents.upload.disallowed_type');
        $workspace->cleanup();
        $source->close();
    }

    public function testUnexpectedNodesAreRetainedWithoutRecursiveCleanup(): void
    {
        $source = $this->source();
        $workspace = ImageWorkerWorkspace::stage($this->root, $source, 1024);
        $secret = $this->root.'/private/secret';
        file_put_contents($secret, 'secret');
        chmod($secret, 0600);
        $output = $workspace->outputPath('cover');
        self::assertTrue(symlink($secret, $output));
        $this->reject(fn () => $workspace->collect('cover', 6, hash('sha256','secret'), $this->policy()), 'documents.upload.image_workspace_unavailable');
        $this->reject(fn () => $workspace->cleanup(), 'documents.upload.image_workspace_unavailable');
        self::assertFileExists($workspace->sourcePath());
        self::assertSame('secret', file_get_contents($secret));
        unlink($output);
        self::assertTrue(link($secret, $output));
        $this->reject(fn () => $workspace->cleanup(), 'documents.upload.image_workspace_unavailable');
        unlink($output);
        $unexpected = $workspace->directory().'/unexpected';
        mkdir($unexpected, 0700);
        $this->reject(fn () => $workspace->cleanup(), 'documents.upload.image_workspace_unavailable');
        self::assertDirectoryExists($unexpected);
        rmdir($unexpected);
        $workspace->cleanup();
        $source->close();
    }

    public function testIncorrectStagedSourceDigestIsRejectedAndKnownFilesRemoved(): void
    {
        $source = $this->source();
        $stream = tmpfile();
        fwrite($stream, stream_get_contents($source->stream()));
        fflush($stream);
        $wrong = new PreparedUpload($stream, 'fixture.png', 'image/png', 'png', $source->size, str_repeat('0', 64));
        $this->reject(fn () => ImageWorkerWorkspace::stage($this->root, $wrong, 1024),
            'documents.upload.image_worker_result_invalid');
        self::assertSame([], glob($this->root.'/system/documents-image-work-*'));
        self::assertSame(0, ftell($stream));
        $wrong->close();
        $source->close();
    }

    public function testCompleteCollectionRejectsUnexpectedMissingOrCorruptFiles(): void
    {
        $source = $this->source();
        $bytes = base64_decode(self::PNG,true);
        $policy = new ImagePolicy(coverMaxWidth:2);
        // The metadata contract is intentionally tested separately from
        // raster validation. The synthetic expected source is 3x2.
        $plan = ImageImportPlan::forImage($policy,3,2,$source->size,usage:ImageUsage::Cover);
        $workspace = ImageWorkerWorkspace::stage($this->root,$source,1024);
        $metadata = ['cover'=>['size'=>strlen($bytes),'sha256'=>hash('sha256',$bytes),'mime'=>'image/png']];
        $manifest = ImageWorkerManifest::encode(basename($workspace->directory()),$source,$policy,$plan,false,1024,$metadata);
        $path = $workspace->directory().'/'.ImageWorkerWorkspace::RESULT;
        file_put_contents($path,$manifest);
        chmod($path,0600);
        $collect = fn () => $workspace->collectResult($source,$policy,$plan,false,1024);
        $this->reject($collect,'documents.upload.image_worker_result_invalid');
        $this->writeOutput($workspace,'cover',$bytes);
        $this->writeOutput($workspace,'modal',$bytes);
        $this->reject($collect,'documents.upload.image_worker_result_invalid');
        unlink($workspace->outputPath('modal'));
        $this->writeOutput($workspace,'cover',str_repeat('x',strlen($bytes)));
        $this->reject($collect,'documents.upload.disallowed_type');
        $this->writeOutput($workspace,'cover',$bytes);
        file_put_contents($workspace->sourcePath(),str_repeat('x',strlen($bytes)));
        $this->reject($collect,'documents.upload.image_worker_result_invalid');
        file_put_contents($workspace->sourcePath(),$bytes);
        $outputs = $collect();
        $workspace->cleanup();
        self::assertSame(['cover'],array_keys($outputs));
        self::assertSame($bytes,stream_get_contents($outputs['cover']->stream()));
        $outputs['cover']->close();
        $source->close();
    }

    private function source(): PreparedUpload
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, base64_decode(self::PNG, true));
        rewind($stream);
        try {
            return (new UploadPreparer())->prepareStream($stream, 'fixture.png', $this->policy());
        } finally {
            fclose($stream);
        }
    }

    private function policy(): UploadPolicy
    {
        return new UploadPolicy(1024, ['image/png'=>'png']);
    }

    private function writeOutput(ImageWorkerWorkspace $workspace, string $preset, string $bytes): void
    {
        $path = $workspace->outputPath($preset);
        self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        self::assertTrue(chmod($path, 0600));
    }

    private function reject(callable $operation, string $key): void
    {
        try {
            $operation();
            self::fail('Expected workspace rejection.');
        } catch (\RuntimeException | \InvalidArgumentException $exception) {
            self::assertSame($key, $exception->getMessage());
        }
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            unlink($path);
            return;
        }
        foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS) as $entry) {
            $this->removeTree($entry->getPathname());
        }
        rmdir($path);
    }
}
