<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageSpace;
use SymSvel\Module\Documents\Upload\PreparedUpload;
use SymSvel\Module\Documents\Upload\UploadPreparer;
use SymSvel\Module\Documents\UploadPolicy;

/**
 * @internal Preparatory file exchange for a single local Linux job.
 * Trusted storage ancestors and a cooperative worker are prerequisites.
 * This is not a filesystem sandbox or a durable recovery journal.
 * Collect and cleanup only after the actual worker has been reaped.
 */
final readonly class ImageWorkerWorkspace
{
    private const SOURCE = 'source.bin';
    private const PREFIX = 'documents-image-work-';

    private function __construct(
        private string $system,
        private array $systemIdentity,
        private string $directory,
        private array $identity,
    ) {}

    private function __clone() {}

    public static function stage(string $storageRoot, PreparedUpload $source, int $maxBytes): self
    {
        if (PHP_OS_FAMILY !== 'Linux' || $maxBytes < 1 || $source->size < 1
            || $source->size > $maxBytes || !preg_match('/\A[a-f0-9]{64}\z/D', $source->sha256)) {
            throw self::invalidResult();
        }
        // Reuse the native storage implementation, including its root
        // validation, staging, digest calculation and no-clobber write.
        $storage = new LocalStorageOperator($storageRoot);
        $root = realpath($storageRoot);
        if ($root === false) {
            throw self::unavailable();
        }
        $system = $root.'/system';
        $systemIdentity = self::directoryNode($system);
        $name = self::PREFIX.bin2hex(random_bytes(16));
        $directory = $system.'/'.$name;
        if (!@mkdir($directory, 0700)) {
            throw self::unavailable();
        }
        $workspace = new self($system, $systemIdentity, $directory, self::directoryNode($directory));

        try {
            $workspace->assertIdentity();
            $stream = $source->stream();
            $stat = fstat($stream);
            if ($stat === false || $stat['size'] !== $source->size) {
                throw self::invalidResult();
            }
            // PreparedUpload is already bounded, caller-owned and must not
            // be mutated concurrently. Recheck its actual copied bytes.
            $written = $storage->write(StorageSpace::SYSTEM, $name.'/'.self::SOURCE, $stream);
            if ($written->size !== $source->size || !hash_equals($source->sha256, $written->sha256)) {
                throw self::invalidResult();
            }
            $workspace->fileNode(self::SOURCE);
            return $workspace;
        } catch (\Throwable $error) {
            // No child has been launched. Remove only our known files.
            $workspace->cleanup();
            throw $error;
        } finally {
            $source->stream();
        }
    }

    /** Internal absolute directory for the trusted worker entry point. */
    public function directory(): string
    {
        $this->assertIdentity();
        return $this->directory;
    }

    public function sourcePath(): string
    {
        $this->fileNode(self::SOURCE);
        return $this->directory.'/'.self::SOURCE;
    }

    /** Fixed output slots, never an arbitrary user-supplied path. */
    public function outputPath(string $preset): string
    {
        $this->assertIdentity();
        return $this->directory.'/'.self::outputName($preset);
    }

    /**
     * After successful transport and confirmed child exit, copy one declared
     * result into an independently owned, bounded PreparedUpload snapshot.
     * The caller supplies the expected result metadata and trusted MIME/size
     * policy. This is byte integrity, not image or publication validation.
     */
    public function collect(string $preset, int $size, string $sha256, UploadPolicy $policy): PreparedUpload
    {
        if ($size < 1 || $size > $policy->maxBytes || !preg_match('/\A[a-f0-9]{64}\z/D', $sha256)) {
            throw self::invalidResult();
        }
        $name = self::outputName($preset);
        $node = $this->fileNode($name);
        if ($node['size'] !== $size) {
            throw self::invalidResult();
        }
        $stream = @fopen($this->directory.'/'.$name, 'rb');
        if ($stream === false) {
            throw self::unavailable();
        }
        $prepared = null;
        try {
            $opened = fstat($stream);
            if ($opened === false || !self::sameNode($opened, $node)
                || $opened['size'] !== $size) {
                throw self::invalidResult();
            }
            $this->fileNode($name, $opened);
            $prepared = (new UploadPreparer())->prepareStream($stream, $name, $policy);
            $this->fileNode($name, $opened);
            if ($prepared->size !== $size || !hash_equals($sha256, $prepared->sha256)) {
                throw self::invalidResult();
            }
            return $prepared;
        } catch (\Throwable $error) {
            $prepared?->close();
            throw $error;
        } finally {
            fclose($stream);
        }
    }

    /**
     * Call only after all users of the job directory have stopped.
     * Unknown or unsafe nodes are retained for explicit reconciliation.
     * No recursive deletion, no destructor cleanup of a possibly live job.
     */
    public function cleanup(): void
    {
        $this->assertIdentity();
        $allowed = [self::SOURCE];
        foreach (ImagePolicy::PRESETS as $preset) {
            $allowed[] = self::outputName($preset);
        }
        $files = [];
        foreach (new \FilesystemIterator($this->directory, \FilesystemIterator::SKIP_DOTS) as $entry) {
            $name = $entry->getFilename();
            if (!in_array($name, $allowed, true)) {
                throw self::unavailable();
            }
            $files[$name] = $this->fileNode($name);
        }
        foreach ($files as $name => $identity) {
            $this->fileNode($name, $identity);
            if (!@unlink($this->directory.'/'.$name)) {
                throw self::unavailable();
            }
        }
        $this->assertIdentity();
        if (!@rmdir($this->directory)) {
            throw self::unavailable();
        }
    }

    private static function outputName(string $preset): string
    {
        if (!in_array($preset, ImagePolicy::PRESETS, true)) {
            throw self::invalidResult();
        }
        return $preset.'.bin';
    }

    private function assertIdentity(): void
    {
        if (!self::sameNode(self::directoryNode($this->system), $this->systemIdentity)
            || !self::sameNode(self::directoryNode($this->directory), $this->identity)) {
            throw self::unavailable();
        }
    }

    private static function directoryNode(string $path): array
    {
        clearstatcache(true, $path);
        $node = @lstat($path);
        if ($node === false || ($node['mode'] & 0170000) !== 0040000 || ($node['mode'] & 0077) !== 0) {
            throw self::unavailable();
        }
        return $node;
    }

    private function fileNode(string $name, ?array $identity = null): array
    {
        $this->assertIdentity();
        $path = $this->directory.'/'.$name;
        clearstatcache(true, $path);
        $node = @lstat($path);
        if ($node === false || ($node['mode'] & 0170000) !== 0100000
            || $node['nlink'] !== 1 || ($node['mode'] & 0077) !== 0
            || ($identity !== null && !self::sameNode($node, $identity))) {
            throw self::unavailable();
        }
        return $node;
    }

    private static function sameNode(array $a, array $b): bool
    {
        return $a['dev'] === $b['dev'] && $a['ino'] === $b['ino'];
    }

    private static function unavailable(): \RuntimeException
    {
        return new \RuntimeException('documents.upload.image_workspace_unavailable');
    }

    private static function invalidResult(): \RuntimeException
    {
        return new \RuntimeException('documents.upload.image_worker_result_invalid');
    }
}
