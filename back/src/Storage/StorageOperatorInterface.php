<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Storage;

/** @internal */
interface StorageOperatorInterface
{
    /** @param resource $source Readable blocking stream, owned by caller. */
    public function write(StorageSpace $space, string $key, mixed $source): StorageWriteResult;

    /** @return resource Readable stream, owned by caller. */
    public function openRead(StorageSpace $space, string $key): mixed;

    public function exists(StorageSpace $space, string $key): bool;

    public function delete(StorageSpace $space, string $key): bool;
}
