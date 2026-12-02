<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Storage;

use SymSvel\Module\Documents\DocumentVisibility;

/** @internal */
enum StorageSpace: string
{
    case PUBLIC = 'public';
    case PRIVATE = 'private';
    case SYSTEM = 'system';

    public static function forDocument(DocumentVisibility $visibility): self
    {
        return self::from($visibility->value);
    }
}
