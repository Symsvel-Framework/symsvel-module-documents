<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageSpace;
use SymSvel\Module\Documents\Upload\PreparedUpload;
use SymSvel\Module\Documents\Upload\UploadPreparer;
use SymSvel\Module\Documents\UploadPolicy;

/**
 * @internal Preparatory file exchange for a single local POSIX job.
 * Trusted storage ancestors and a cooperative worker are prerequisites.
 * This is not a filesystem sandbox or a durable recovery journal.
 * Collect and cleanup only after the actual worker has been reaped.
 */
final readonly class ImageWorkerWorkspace
{
    private const SOURCE = 'source.bin';
    public const RESULT = 'result.json';
    public const PREFIX = 'documents-image-work-';

    private function __construct(
        private string $system,
        private array $systemIdentity,
        private string $directory,
        private array $identity,
    ) {}

    private function __clone() {}

    public static function stage(string $storageRoot, PreparedUpload $source, int $maxBytes): self
    {
        if (!in_array(PHP_OS_FAMILY, ['Linux', 'Darwin'], true) || $maxBytes < 1 || $source->size < 1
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

    /** Reopen an existing, exclusively staged job in the trusted child. */
    public static function attach(string $storageRoot, string $directory): self
    {
        $workspace = self::reopen($storageRoot, $directory);
        $workspace->assertFileSet([self::SOURCE]);

        return $workspace;
    }

    /**
     * @internal Maintenance only, with all parent/child writers quiesced.
     * A partial or empty workspace is evidence, not an admitted worker job.
     */
    public static function reopen(string $storageRoot, string $directory): self
    {
        if (!in_array(PHP_OS_FAMILY, ['Linux', 'Darwin'], true)) {
            throw self::unavailable();
        }
        // Validate the same trusted root as stage(), not a request path.
        new LocalStorageOperator($storageRoot);
        $root = realpath($storageRoot);
        if ($root === false || dirname($directory) !== $root.'/system'
            || !preg_match('/\Adocuments-image-work-[a-f0-9]{32}\z/D', basename($directory))) {
            throw self::unavailable();
        }
        $system = $root.'/system';
        return new self($system, self::directoryNode($system), $directory, self::directoryNode($directory));
    }

    /** Child-only bounded source copy; verify identity, digest and actual MIME. */
    public function prepareSource(int $size, string $sha256, UploadPolicy $policy): PreparedUpload
    {
        if ($size < 1 || $size > $policy->maxBytes || !preg_match('/\A[a-f0-9]{64}\z/D', $sha256)) {
            throw self::invalidResult();
        }
        $stream = $this->openKnownFile(self::SOURCE, $size);
        $prepared = null;
        try {
            $stat = fstat($stream);
            if ($stat === false || $stat['size'] !== $size) {
                throw self::invalidResult();
            }
            $prepared = (new UploadPreparer())->prepareStream($stream, self::SOURCE, $policy);
            $this->fileNode(self::SOURCE, $stat);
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

    /** Read a preflight-only job after successful transport and child exit. */
    public function collectPreflight(
        PreparedUpload $source,
        ImagePolicy $policy,
        string $policyRevision,
        ImageDecodeBudget $budget,
        int $maxOutputBytes,
        ImageUsage $usage,
        ?int $businessMaxBytes = null,
    ): ImagePreflight {
        $this->assertFileSet([self::SOURCE, self::RESULT]);
        $this->assertSource($source);
        $report = ImagePreflight::decode(
            $this->readBounded(self::RESULT, ImagePreflight::MAX_BYTES),
            basename($this->directory), $source, $policy, $policyRevision,
            $budget, $maxOutputBytes, $usage, $businessMaxBytes,
        );
        $this->assertFileSet([self::SOURCE, self::RESULT]);
        return $report;
    }

    /**
     * Collect the entire expected result only after successful transport
     * and actual child exit. No returned partial set. The expected plan is
     * independently supplied by the caller, not reconstructed from output
     * metadata. Do not decode untrusted raster bytes in the parent.
     *
     * @return array<string,PreparedUpload>
     */
    public function collectResult(
        PreparedUpload $source,
        ImagePolicy $policy,
        ImageImportPlan $expectedPlan,
        bool $confirmed,
        int $maxOutputBytes,
    ): array {
        $json = $this->readBounded(self::RESULT, ImageWorkerManifest::MAX_BYTES);
        $metadata = ImageWorkerManifest::decode(
            $json, basename($this->directory), $source, $policy, $expectedPlan, $confirmed, $maxOutputBytes,
        );
        $expected = [self::SOURCE, self::RESULT];
        foreach (array_keys($metadata) as $slot) {
            $expected[] = self::outputName($slot);
        }
        $this->assertFileSet($expected);
        $this->assertSource($source);
        $mime = ImageWorkerManifest::outputMime($source->mimeType);
        $outputPolicy = new UploadPolicy($maxOutputBytes, [$mime=>substr($mime,6)]);
        $outputs = [];
        try {
            foreach ($metadata as $slot => $item) {
                $outputs[$slot] = $this->collect($slot, $item['size'], $item['sha256'], $outputPolicy);
            }
            $this->assertFileSet($expected);
            return $outputs;
        } catch (\Throwable $error) {
            foreach ($outputs as $output) {
                $output->close();
            }
            throw $error;
        }
    }

    private function assertFileSet(array $expected): void
    {
        $this->assertIdentity();
        $actual = [];
        foreach (new \FilesystemIterator($this->directory, \FilesystemIterator::SKIP_DOTS) as $entry) {
            $name = $entry->getFilename();
            if (!in_array($name, $expected, true)) {
                throw self::invalidResult();
            }
            $this->fileNode($name);
            $actual[] = $name;
        }
        sort($expected, SORT_STRING);
        sort($actual, SORT_STRING);
        if ($actual !== $expected) {
            throw self::invalidResult();
        }
    }

    /** @return resource */
    private function openKnownFile(string $name, int $maxBytes): mixed
    {
        $node = $this->fileNode($name);
        if ($node['size'] < 1 || $node['size'] > $maxBytes) {
            throw self::invalidResult();
        }
        $stream = @fopen($this->directory.'/'.$name, 'rb');
        if ($stream === false) {
            throw self::unavailable();
        }
        try {
            $opened = fstat($stream);
            if ($opened === false || !self::sameNode($opened, $node) || $opened['size'] !== $node['size']) {
                throw self::invalidResult();
            }
            $this->fileNode($name, $opened);
            return $stream;
        } catch (\Throwable $error) {
            fclose($stream);
            throw $error;
        }
    }

    private function readBounded(string $name, int $maxBytes): string
    {
        $stream = $this->openKnownFile($name, $maxBytes);
        try {
            $stat = fstat($stream);
            $bytes = stream_get_contents($stream, $maxBytes + 1);
            if ($stat === false || $bytes === false || strlen($bytes) !== $stat['size'] || strlen($bytes) > $maxBytes) {
                throw self::invalidResult();
            }
            $this->fileNode($name, $stat);
            return $bytes;
        } finally {
            fclose($stream);
        }
    }

    private function assertSource(PreparedUpload $source): void
    {
        $stream = $this->openKnownFile(self::SOURCE, $source->size);
        try {
            $stat = fstat($stream);
            $hash = hash_init('sha256');
            if ($stat === false || $stat['size'] !== $source->size
                || hash_update_stream($hash, $stream, $source->size + 1) !== $source->size
                || !hash_equals($source->sha256, hash_final($hash))) {
                throw self::invalidResult();
            }
            $this->fileNode(self::SOURCE, $stat);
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
        $files = $this->knownFiles();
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

    /** @return array<string,array> */
    private function knownFiles(): array
    {
        $this->assertIdentity();
        $allowed = [self::SOURCE, self::RESULT];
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
        ksort($files, SORT_STRING);
        return $files;
    }

    /**
     * @internal Maintenance evidence, with quiesced writers. Never a proof
     * of valid image output or authorization to publish. Bound each read.
     *
     * @return array{fingerprint:string,files:array<string,array{size:int,sha256:string}>}
     */
    public function recoveryEvidence(): array
    {
        $nodes = $this->knownFiles();
        $evidence = [];
        $identity = [];
        foreach ($nodes as $name => $node) {
            $max = $name === self::RESULT ? ImageWorkerManifest::MAX_BYTES : 256*1024*1024;
            if ($node['size'] < 0 || $node['size'] > $max) {
                throw self::unavailable();
            }
            // Empty and partial files can be legitimate crash remnants.
            $stream = @fopen($this->directory.'/'.$name, 'rb');
            if ($stream === false) {
                throw self::unavailable();
            }
            try {
                $opened = fstat($stream);
                if ($opened === false || $opened !== $node) {
                    // Ignore atime, which reading the file itself may change.
                    if ($opened === false || self::evidenceNode($opened) !== self::evidenceNode($node)) {
                        throw self::unavailable();
                    }
                }
                $hash = hash_init('sha256');
                if (hash_update_stream($hash,$stream,$node['size']+1) !== $node['size']
                    || self::evidenceNode($this->fileNode($name,$node)) !== self::evidenceNode($node)) {
                    throw self::unavailable();
                }
                $evidence[$name] = ['size'=>$node['size'],'sha256'=>hash_final($hash)];
                $identity[$name] = self::evidenceNode($node);
            } finally {
                fclose($stream);
            }
        }
        $current = array_map(self::evidenceNode(...),$this->knownFiles());
        if ($current !== $identity) {
            throw self::unavailable();
        }
        $fingerprint = hash('sha256',json_encode([
            'job'=>basename($this->directory),
            'system'=>[$this->systemIdentity['dev'],$this->systemIdentity['ino']],
            'directory'=>[$this->identity['dev'],$this->identity['ino']],
            'nodes'=>$identity,'files'=>$evidence,
        ],JSON_THROW_ON_ERROR));

        return ['fingerprint'=>$fingerprint,'files'=>$evidence];
    }

    private static function evidenceNode(array $node): array
    {
        return array_intersect_key($node,array_flip(['dev','ino','mode','nlink','uid','gid','size','mtime','ctime']));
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
