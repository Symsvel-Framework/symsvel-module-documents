<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Storage;

/**
 * Local filesystem implementation. The root and its parent directories must
 * be provisioned and writable only by trusted application/maintenance actors.
 *
 * @internal
 */
final class LocalStorageOperator implements StorageOperatorInterface
{
    private readonly string $root;

    public function __construct(
        string $root,
        private readonly StoragePathResolver $paths = new StoragePathResolver(),
    ) {
        if ('' === $root || (!str_starts_with($root, '/') && 1 !== preg_match('~\A[A-Za-z]:[\\\\/]~', $root))) {
            throw new \InvalidArgumentException('documents.storage.invalid_root');
        }

        $root = rtrim($root, '/\\');
        if ('' === $root || 1 === preg_match('/\A[A-Za-z]:\z/', $root)) {
            throw new \InvalidArgumentException('documents.storage.invalid_root');
        }
        $canonical = realpath($root);
        if (false === $canonical || dirname($canonical) === $canonical || is_link($root) || !is_dir($canonical)) {
            throw new \InvalidArgumentException('documents.storage.invalid_root');
        }

        $this->root = $canonical;
    }

    public function write(StorageSpace $space, string $key, mixed $source): StorageWriteResult
    {
        if (!is_resource($source) || 'stream' !== get_resource_type($source)) {
            throw new \InvalidArgumentException('documents.storage.invalid_stream');
        }

        $target = $this->locate($space, $key, true);
        if (null === $target || null !== $this->node($target)) {
            throw new \RuntimeException('documents.storage.already_exists');
        }

        // Stage outside the HTTP-served directory, on the same filesystem.
        $temporary = $this->root.'/.documents-'.bin2hex(random_bytes(16)).'.tmp';
        $destination = @fopen($temporary, 'xb');
        if (false === $destination) {
            throw new \RuntimeException('documents.storage.write_failed');
        }

        try {
            if (!@chmod($temporary, 0600)) {
                throw new \RuntimeException('documents.storage.write_failed');
            }
            $hash = hash_init('sha256');
            $size = 0;
            while (!feof($source)) {
                $chunk = @fread($source, 65536);
                if (false === $chunk || ('' === $chunk && !feof($source))) {
                    throw new \RuntimeException('documents.storage.read_failed');
                }

                $length = strlen($chunk);
                $offset = 0;
                while ($offset < $length) {
                    $written = @fwrite($destination, substr($chunk, $offset));
                    if (false === $written || 0 === $written) {
                        throw new \RuntimeException('documents.storage.write_failed');
                    }
                    $offset += $written;
                }
                $size += $length;
                hash_update($hash, $chunk);
            }

            if (!@fflush($destination) || !@fsync($destination)) {
                throw new \RuntimeException('documents.storage.write_failed');
            }
            if (!@chmod($temporary, StorageSpace::PUBLIC === $space ? 0644 : 0600)) {
                throw new \RuntimeException('documents.storage.write_failed');
            }
            fclose($destination);

            // Revalidate the parent path before atomic no-clobber publication.
            if ($target !== $this->locate($space, $key, false)) {
                throw new \RuntimeException('documents.storage.write_failed');
            }
            if (null !== $this->node($target)) {
                throw new \RuntimeException('documents.storage.already_exists');
            }
            // link() is atomic and cannot overwrite a concurrent writer.
            // Never fall back to a non-atomic copy or overwrite-capable rename.
            if (!@link($temporary, $target)) {
                throw new \RuntimeException(null !== $this->node($target)
                    ? 'documents.storage.already_exists'
                    : 'documents.storage.write_failed');
            }

            return new StorageWriteResult($size, hash_final($hash));
        } finally {
            if (is_resource($destination)) {
                fclose($destination);
            }
            if (!@unlink($temporary)) {
                throw new \RuntimeException('documents.storage.cleanup_failed');
            }
        }
    }

    public function openRead(StorageSpace $space, string $key): mixed
    {
        $path = $this->locate($space, $key, false);
        $node = null === $path ? null : $this->regularFile($path);
        if (null === $node) {
            throw new \RuntimeException('documents.storage.not_found');
        }

        $stream = @fopen($path, 'rb');
        if (false === $stream) {
            throw new \RuntimeException('documents.storage.read_failed');
        }

        $opened = fstat($stream);
        if (false === $opened || 0100000 !== ($opened['mode'] & 0170000)
            || $opened['dev'] !== $node['dev'] || $opened['ino'] !== $node['ino']) {
            fclose($stream);
            throw new \RuntimeException('documents.storage.unsafe_node');
        }

        return $stream;
    }

    public function exists(StorageSpace $space, string $key): bool
    {
        $path = $this->locate($space, $key, false);

        return null !== $path && null !== $this->regularFile($path);
    }

    public function delete(StorageSpace $space, string $key): bool
    {
        $path = $this->locate($space, $key, false);
        if (null === $path || null === $this->regularFile($path)) {
            return false;
        }
        if (!@unlink($path)) {
            throw new \RuntimeException('documents.storage.delete_failed');
        }

        return true;
    }

    private function locate(StorageSpace $space, string $key, bool $createDirectories): ?string
    {
        $segments = explode('/', $this->paths->validateKey($key));
        $filename = array_pop($segments);
        $directory = $this->root;
        $rootNode = $this->node($directory);
        if (null === $rootNode || 0040000 !== ($rootNode['mode'] & 0170000)) {
            throw new \RuntimeException('documents.storage.unsafe_node');
        }

        foreach ([$space->value, ...$segments] as $segment) {
            $directory .= DIRECTORY_SEPARATOR.$segment;
            $node = $this->node($directory);
            if (null === $node && $createDirectories) {
                @mkdir($directory, StorageSpace::PUBLIC === $space ? 0755 : 0700);
                $node = $this->node($directory);
                if (null === $node) {
                    throw new \RuntimeException('documents.storage.write_failed');
                }
            }
            if (null === $node) {
                return null;
            }
            if (0040000 !== ($node['mode'] & 0170000)) {
                throw new \RuntimeException('documents.storage.unsafe_node');
            }
        }

        return $directory.DIRECTORY_SEPARATOR.$filename;
    }

    /** @return array<string|int, mixed>|null */
    private function node(string $path): ?array
    {
        clearstatcache(true, $path);
        $node = @lstat($path);

        return false === $node ? null : $node;
    }

    /** @return array<string|int, mixed>|null */
    private function regularFile(string $path): ?array
    {
        $node = $this->node($path);
        if (null !== $node && 0100000 !== ($node['mode'] & 0170000)) {
            throw new \RuntimeException('documents.storage.unsafe_node');
        }

        return $node;
    }
}
