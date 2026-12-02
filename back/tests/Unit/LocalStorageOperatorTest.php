<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageSpace;

final class LocalStorageOperatorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symsvel-documents-'.bin2hex(random_bytes(12));
        self::assertTrue(mkdir($this->root, 0700));
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    #[DataProvider('spaces')]
    public function testStreamingLifecycleAndChecksum(StorageSpace $space): void
    {
        $operator = new LocalStorageOperator($this->root);
        $key = 'nested/142/file.bin';
        $data = random_bytes(170000);
        self::assertFalse($operator->exists($space, $key));
        self::assertFalse($operator->delete($space, $key));

        $source = fopen('php://temp', 'w+b');
        fwrite($source, $data);
        rewind($source);
        try {
            $result = $operator->write($space, $key, $source);
            self::assertTrue(is_resource($source));
            self::assertSame(strlen($data), $result->size);
            self::assertSame(hash('sha256', $data), $result->sha256);
        } finally {
            fclose($source);
        }

        self::assertSame([], glob($this->root.'/.documents-*.tmp'));
        self::assertTrue($operator->exists($space, $key));
        self::assertFileExists($this->root.'/'.$space->value.'/'.$key);
        $stream = $operator->openRead($space, $key);
        try {
            self::assertSame($data, stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
        self::assertTrue($operator->delete($space, $key));
        self::assertFalse($operator->exists($space, $key));
    }

    public static function spaces(): iterable
    {
        foreach (StorageSpace::cases() as $space) {
            yield $space->value => [$space];
        }
    }

    public function testCannotOverwriteExistingFile(): void
    {
        $operator = new LocalStorageOperator($this->root);
        $source = fopen('php://temp', 'w+b');
        fwrite($source, 'original');
        rewind($source);
        try {
            $operator->write(StorageSpace::PRIVATE, 'same.txt', $source);
            rewind($source);
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('documents.storage.already_exists');
            $operator->write(StorageSpace::PRIVATE, 'same.txt', $source);
        } finally {
            fclose($source);
            self::assertSame('original', file_get_contents($this->root.'/private/same.txt'));
            self::assertSame([], glob($this->root.'/.documents-*.tmp'));
        }
    }

    public function testMissingReadAndInvalidStream(): void
    {
        $operator = new LocalStorageOperator($this->root);
        try {
            $operator->openRead(StorageSpace::PRIVATE, 'missing.txt');
            self::fail('Expected missing file rejection.');
        } catch (\RuntimeException $exception) {
            self::assertSame('documents.storage.not_found', $exception->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('documents.storage.invalid_stream');
        $operator->write(StorageSpace::PRIVATE, 'file.txt', 'not a resource');
    }

    public function testZeroByteFileAndIndependentSpaces(): void
    {
        $operator = new LocalStorageOperator($this->root);
        $source = fopen('php://temp', 'w+b');
        try {
            $result = $operator->write(StorageSpace::PRIVATE, 'empty.bin', $source);
            self::assertSame(0, $result->size);
            self::assertSame(hash('sha256', ''), $result->sha256);
            self::assertFalse($operator->exists(StorageSpace::PUBLIC, 'empty.bin'));
            $operator->write(StorageSpace::PUBLIC, 'empty.bin', $source);
            self::assertTrue($operator->exists(StorageSpace::PRIVATE, 'empty.bin'));
            self::assertTrue($operator->exists(StorageSpace::PUBLIC, 'empty.bin'));
        } finally {
            fclose($source);
        }
    }

    public function testRejectsSymlinkDirectoryAndFile(): void
    {
        mkdir($this->root.'/outside', 0700);
        mkdir($this->root.'/private', 0700);
        file_put_contents($this->root.'/outside/secret.txt', 'secret');
        if (!@symlink($this->root.'/outside', $this->root.'/private/escape')
            || !@symlink($this->root.'/outside/secret.txt', $this->root.'/private/link.txt')) {
            self::markTestSkipped('Filesystem does not support symlink creation.');
        }

        $operator = new LocalStorageOperator($this->root);
        foreach (['escape/secret.txt', 'link.txt'] as $key) {
            foreach (['exists', 'openRead', 'delete'] as $method) {
                try {
                    $operator->$method(StorageSpace::PRIVATE, $key);
                    self::fail('Expected unsafe node rejection.');
                } catch (\RuntimeException $exception) {
                    self::assertSame('documents.storage.unsafe_node', $exception->getMessage());
                }
            }
        }

        $source = fopen('php://temp', 'w+b');
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('documents.storage.unsafe_node');
            $operator->write(StorageSpace::PRIVATE, 'escape/new.txt', $source);
        } finally {
            fclose($source);
            self::assertFileDoesNotExist($this->root.'/outside/new.txt');
            self::assertSame('secret', file_get_contents($this->root.'/outside/secret.txt'));
        }
    }

    public function testRejectsRelativeRoot(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('documents.storage.invalid_root');
        new LocalStorageOperator('.');
    }

    public function testRejectsFilesystemRoot(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('documents.storage.invalid_root');
        new LocalStorageOperator(DIRECTORY_SEPARATOR);
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            unlink($path);

            return;
        }
        foreach (scandir($path) as $entry) {
            if ('.' !== $entry && '..' !== $entry) {
                $this->removeTree($path.'/'.$entry);
            }
        }
        rmdir($path);
    }
}
