<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\ImageProcessingLock;
use SymSvel\Module\Documents\Image\ImageWorkerSupervisor;
use SymSvel\Module\Documents\Image\ImageWorkerRejected;
use SymSvel\Module\Documents\Image\ImageWorkerRejection;

final class ImageWorkerSupervisorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_setrlimit')
            || !function_exists('pcntl_alarm') || !function_exists('proc_open')) {
            if (getenv('SYMSVEL_DOCUMENTS_QUALIFY_GD') === '1') {
                self::fail('Linux worker QA prerequisites unavailable.');
            }
            self::markTestSkipped('Linux worker QA prerequisites unavailable.');
        }
        $this->root = sys_get_temp_dir().'/symsvel-worker-'.bin2hex(random_bytes(16));
        self::assertTrue(mkdir($this->root, 0700));
        self::assertTrue(mkdir($this->root.'/system', 0700));
    }

    protected function tearDown(): void
    {
        if (!isset($this->root)) {
            return;
        }
        $path = $this->root.'/system/documents-image-processing.lock';
        if (is_file($path)) {
            unlink($path);
        }
        rmdir($this->root.'/system');
        rmdir($this->root);
    }

    public function testSuccessfulTransportAndRealContention(): void
    {
        $supervisor = $this->supervisor();
        $supervisor->run([$this->root, 'normal']);
        (new ImageProcessingLock($this->root))->run(function () use ($supervisor): void {
            $this->assertFailure($supervisor, 'normal', 'documents.upload.image_processing_busy');
        });
        $supervisor->run([$this->root, 'normal']);
        self::assertFileExists($this->root.'/system/documents-image-processing.lock');
    }

    public function testCanonicalRejectionPreservesOnlyTheTypedReason(): void
    {
        try {
            $this->supervisor()->run([$this->root, 'rejected']);
            self::fail('Expected functional refusal.');
        } catch (ImageWorkerRejected $error) {
            self::assertSame(ImageWorkerRejection::ConfirmationRequired, $error->reason);
            self::assertSame('documents.upload.image_confirmation_required', $error->getMessage());
        }
        $this->supervisor()->run([$this->root, 'normal']);
        self::assertNull(ImageWorkerRejection::fromFailure(new \RuntimeException('private diagnostic')));
        self::assertNull(ImageWorkerRejection::fromFailure(new \TypeError('documents.upload.invalid_image')));
    }

    public static function failures(): iterable
    {
        foreach (['wrong-id','partial','extra','stderr','nonzero','empty','busy-forged','flood','signal','rejected-wrong-exit','rejected-wrong-id','rejected-stderr','rejected-unknown','rejected-duplicate'] as $mode) {
            yield $mode => [$mode, 'documents.upload.image_worker_failed'];
        }
        yield 'timeout' => ['timeout', 'documents.upload.image_worker_timeout'];
    }

    #[DataProvider('failures')]
    public function testInvalidTransportFailsAndNextWorkerCanRun(string $mode, string $key): void
    {
        $this->assertFailure($this->supervisor($mode === 'timeout' ? 1 : 5), $mode, $key);
        $this->supervisor()->run([$this->root, 'normal']);
        self::assertFileExists($this->root.'/system/documents-image-processing.lock');
    }

    private function supervisor(int $timeout = 5): ImageWorkerSupervisor
    {
        return new ImageWorkerSupervisor(PHP_BINARY, dirname(__DIR__).'/Fixtures/image-worker-transport.php', $timeout);
    }

    private function assertFailure(ImageWorkerSupervisor $supervisor, string $mode, string $key): void
    {
        try {
            $supervisor->run([$this->root, $mode]);
            self::fail('Unexpected worker success');
        } catch (\RuntimeException $error) {
            self::assertSame($key, $error->getMessage());
        }
    }
}
