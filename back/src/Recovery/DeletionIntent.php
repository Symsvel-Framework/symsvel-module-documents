<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Recovery;

use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Storage\StoragePathResolver;

/** @internal */
final readonly class DeletionIntent
{
    public function __construct(
        public string $id,
        public string $storageKey,
        public DocumentVisibility $visibility,
        public string $storageIdentity,
    ) {
        (new StoragePathResolver())->validateKey($storageKey);
        if (1 !== preg_match('/\A[0-9a-f]{32}\z/D', $id)
            || !hash_equals(hash('sha256', $visibility->value."\0".$storageKey), $storageIdentity)) {
            throw new \InvalidArgumentException('documents.metadata.corrupt');
        }
    }
}
