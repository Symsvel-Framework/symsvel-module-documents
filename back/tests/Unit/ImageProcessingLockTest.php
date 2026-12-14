<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\ImageProcessingLock;

final class ImageProcessingLockTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symsvel-image-lock-'.bin2hex(random_bytes(16));
        self::assertTrue(mkdir($this->root, 0700));
        self::assertTrue(mkdir($this->root.'/system', 0700));
    }

    protected function tearDown(): void
    {
        $path = $this->root.'/system/documents-image-processing.lock';
        if (is_file($path) || is_link($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            rmdir($path);
        }
        if (is_file($this->root.'/unrelated')) {
            unlink($this->root.'/unrelated');
        }
        rmdir($this->root.'/system');
        rmdir($this->root);
    }

    public function testExclusiveNonblockingAdmissionAndPermanentFile(): void
    {
        $first = new ImageProcessingLock($this->root);
        $second = new ImageProcessingLock($this->root);
        $path = $this->root.'/system/documents-image-processing.lock';
        self::assertSame('done', $first->run(function () use ($second): string {
            $this->assertFailure($second, 'documents.upload.image_processing_busy');
            return 'done';
        }));
        self::assertFileExists($path);
        clearstatcache(true, $path);
        $inode = fileinode($path);
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame(0600, fileperms($path) & 0777);
        }
        self::assertSame('again', $second->run(static fn (): string => 'again'));
        clearstatcache(true, $path);
        self::assertSame($inode, fileinode($path));
        self::assertSame('', file_get_contents($path));
    }

    public function testExceptionReleasesTheGuard(): void
    {
        $lock = new ImageProcessingLock($this->root);
        $expected = new \LogicException('synthetic worker failure');
        try {
            $lock->run(static fn () => throw $expected);
            self::fail('Expected failure');
        } catch (\LogicException $actual) {
            self::assertSame($expected, $actual);
        }
        self::assertSame(42, $lock->run(static fn (): int => 42));
    }

    public function testInvalidLockNodesAreNotModified(): void
    {
        $path = $this->root.'/system/documents-image-processing.lock';
        $lock = new ImageProcessingLock($this->root);
        mkdir($path);
        $this->assertFailure($lock, 'documents.upload.image_lock_unavailable');
        rmdir($path);
        file_put_contents($path, 'unrelated bytes');
        $this->assertFailure($lock, 'documents.upload.image_lock_unavailable');
        self::assertSame('unrelated bytes', file_get_contents($path));
        unlink($path);
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }
        file_put_contents($this->root.'/unrelated', '');
        self::assertTrue(symlink($this->root.'/unrelated', $path));
        $this->assertFailure($lock, 'documents.upload.image_lock_unavailable');
        self::assertTrue(is_link($path));
        unlink($path);
        self::assertTrue(link($this->root.'/unrelated', $path));
        $this->assertFailure($lock, 'documents.upload.image_lock_unavailable');
        self::assertSame('', file_get_contents($this->root.'/unrelated'));
    }

    public function testRealChildDeathReleasesOnlyItsOwnLock(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            if (getenv('SYMSVEL_DOCUMENTS_QUALIFY_GD') === '1') {
                self::fail('Linux QA requires pcntl and posix');
            }
            self::markTestSkipped('Process crash qualification needs pcntl and posix');
        }
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($sockets);
        [$parent, $child] = $sockets;
        $pid = pcntl_fork();
        if ($pid === 0) {
            fclose($parent);
            try {
                (new ImageProcessingLock($this->root))->run(static function () use ($child): void {
                    fwrite($child, "ready\n");
                    fflush($child);
                    sleep(30);
                });
                exit(91);
            } catch (\Throwable) {
                exit(92);
            }
        }
        fclose($child);
        self::assertGreaterThan(0, $pid);
        $reaped = false;
        try {
            stream_set_timeout($parent, 5);
            self::assertSame("ready\n", fgets($parent));
            $lock = new ImageProcessingLock($this->root);
            $this->assertFailure($lock, 'documents.upload.image_processing_busy');
            self::assertTrue(posix_kill($pid, SIGKILL));
            self::assertSame($pid, pcntl_waitpid($pid, $status));
            $reaped = true;
            self::assertTrue(pcntl_wifsignaled($status));
            self::assertSame(SIGKILL, pcntl_wtermsig($status));
            self::assertSame('recovered', $lock->run(static fn (): string => 'recovered'));
        } finally {
            fclose($parent);
            if (!$reaped) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
        }
    }

    private function assertFailure(ImageProcessingLock $lock, string $key): void
    {
        try {
            $lock->run(static fn () => self::fail('Work must not be admitted'));
            self::fail('Expected lock rejection');
        } catch (\RuntimeException $exception) {
            self::assertSame($key, $exception->getMessage());
        }
    }
}
