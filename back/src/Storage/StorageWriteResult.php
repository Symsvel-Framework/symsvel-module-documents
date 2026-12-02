<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Storage;

/** @internal */
final readonly class StorageWriteResult
{
    public function __construct(
        public int $size,
        public string $sha256,
    ) {
    }
}
