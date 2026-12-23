<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/**
 * @internal Cooperative, local, nonblocking admission to synchronous image work.
 * The existing trusted storage root/system directory must already be provisioned.
 * All image workers for this volume must use this same permanent inode.
 * Never remove the lock file during cleanup. Not a distributed/host-wide lock.
 */
final readonly class ImageProcessingLock
{
    private string $root;

    public function __construct(string $storageRoot)
    {
        if ($storageRoot === '' || (!str_starts_with($storageRoot, '/')
            && preg_match('~\A[A-Za-z]:[\\\\/]~', $storageRoot) !== 1)) {
            throw new \RuntimeException('documents.upload.image_lock_unavailable');
        }
        $root = rtrim($storageRoot, '/\\');
        $canonical = realpath($root);
        if ($canonical === false || dirname($canonical) === $canonical || is_link($root) || !is_dir($canonical)) {
            throw new \RuntimeException('documents.upload.image_lock_unavailable');
        }
        $this->root = $canonical;
    }

    /**
     * @template T
     * @param callable():T $work
     * @return T
     *
     * Only synchronous, fully completed work belongs inside this callback.
     * Returning a generator, promise, or leaving a child running is forbidden.
     * For a future isolated decoder the executing worker must hold the guard
     * throughout its own lifetime; a supervising HTTP parent alone is not
     * sufficient, as its death could otherwise admit another live worker.
     */
    public function run(callable $work): mixed
    {
        $directory = $this->root.DIRECTORY_SEPARATOR.'system';
        $directoryNode = $this->directory($directory);
        $path = $directory.DIRECTORY_SEPARATOR.'documents-image-processing.lock';
        clearstatcache(true, $path);
        $node = @lstat($path);
        if ($node !== false) {
            $this->assertRegular($node);
        }

        // Exclusive creation, or open existing without truncation. No unlink.
        $handle = $node === false ? @fopen($path, 'x+b') : false;
        $created = $handle !== false;
        if (!$created) {
            clearstatcache(true, $path);
            $node = @lstat($path);
            if ($node === false) {
                throw new \RuntimeException('documents.upload.image_lock_unavailable');
            }
            $this->assertRegular($node);
            $handle = @fopen($path, 'r+b');
        }
        if ($handle === false) {
            throw new \RuntimeException('documents.upload.image_lock_unavailable');
        }

        try {
            $this->assertIdentity($directory, $directoryNode, $path, $handle, false);
            if ($created && PHP_OS_FAMILY !== 'Windows' && !@chmod($path, 0600)) {
                throw new \RuntimeException('documents.upload.image_lock_unavailable');
            }
            $this->assertIdentity($directory, $directoryNode, $path, $handle, true);
            $wouldBlock = 0;
            if (!@flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                throw new \RuntimeException($wouldBlock === 1
                    ? 'documents.upload.image_processing_busy'
                    : 'documents.upload.image_lock_unavailable');
            }
            $this->assertIdentity($directory, $directoryNode, $path, $handle, true);
            $result = $work();
            $this->assertIdentity($directory, $directoryNode, $path, $handle, true);
            return $result;
        } finally {
            fclose($handle);
        }
    }

    private function directory(string $path): array
    {
        clearstatcache(true, $path);
        $node = @lstat($path);
        if ($node === false || ($node['mode'] & 0170000) !== 0040000
            || (PHP_OS_FAMILY !== 'Windows' && ($node['mode'] & 0077) !== 0)) {
            throw new \RuntimeException('documents.upload.image_lock_unavailable');
        }
        return $node;
    }

    private function assertRegular(array $node): void
    {
        if (($node['mode'] & 0170000) !== 0100000 || $node['nlink'] !== 1 || $node['size'] !== 0) {
            throw new \RuntimeException('documents.upload.image_lock_unavailable');
        }
    }

    /** @param resource $handle */
    private function assertIdentity(string $directory, array $originalDirectory, string $path, mixed $handle, bool $checkMode): void
    {
        $currentDirectory = $this->directory($directory);
        clearstatcache(true, $path);
        $current = @lstat($path);
        $opened = fstat($handle);
        if ($current === false || $opened === false
            || $currentDirectory['dev'] !== $originalDirectory['dev']
            || $currentDirectory['ino'] !== $originalDirectory['ino']) {
            throw new \RuntimeException('documents.upload.image_lock_unavailable');
        }
        $this->assertRegular($current);
        $this->assertRegular($opened);
        if ($current['dev'] !== $opened['dev'] || $current['ino'] !== $opened['ino']
            || ($checkMode && PHP_OS_FAMILY !== 'Windows'
                && (($current['mode'] & 0077) !== 0 || ($opened['mode'] & 0077) !== 0))) {
            throw new \RuntimeException('documents.upload.image_lock_unavailable');
        }
    }
}
