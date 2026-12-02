<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents;

use SymSvel\Module\Documents\Storage\StoragePathResolver;

final readonly class Document
{
    public \DateTimeImmutable $createdAt;

    public function __construct(
        public string $id,
        public string $originalName,
        public string $storageKey,
        public string $mimeType,
        public int $size,
        public string $sha256,
        public DocumentVisibility $visibility,
        \DateTimeImmutable $createdAt,
    ) {
        if (1 !== preg_match('/\A[0-9a-f]{32}\z/D', $id)
            || 1 !== preg_match('~\A[^\x00-\x1f\x7f/\\\\]{1,255}\z~uD', $originalName)
            || in_array($originalName, ['.', '..'], true)
            || 1 !== preg_match('~\A[a-z0-9][a-z0-9!#$&^_.+-]*/[a-z0-9][a-z0-9!#$&^_.+-]*\z~D', $mimeType)
            || strlen($mimeType) > 127
            || $size < 0
            || 1 !== preg_match('/\A[0-9a-f]{64}\z/D', $sha256)
        ) {
            throw new \InvalidArgumentException('documents.metadata.invalid');
        }

        (new StoragePathResolver())->validateKey($storageKey);
        $utc = $createdAt->setTimezone(new \DateTimeZone('UTC'));
        $this->createdAt = $utc->setTime((int) $utc->format('H'), (int) $utc->format('i'), (int) $utc->format('s'));
    }

    /** @internal */
    public function storageIdentity(): string
    {
        return hash('sha256', $this->visibility->value."\0".$this->storageKey);
    }
}
