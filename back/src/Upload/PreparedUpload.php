<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Upload;

/** @internal Owns a temporary stream; callers must close it in finally. */
final class PreparedUpload
{
    /** @param resource $stream */
    public function __construct(
        private mixed $stream,
        public readonly string $originalName,
        public readonly string $mimeType,
        public readonly string $extension,
        public readonly int $size,
        public readonly string $sha256,
    ) {
    }

    /** @return resource */
    public function stream(): mixed
    {
        if (!is_resource($this->stream) || !rewind($this->stream)) {
            throw new \RuntimeException('documents.upload.read_failed');
        }

        return $this->stream;
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
        $this->stream = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    private function __clone()
    {
    }
}
