<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/** Unoriented container dimensions only. This is not a validated decoded image. */
final readonly class ImageHeader
{
    /** @internal Produced by ImageHeaderProbe. */
    public function __construct(
        public string $mimeType,
        public int $rawWidth,
        public int $rawHeight,
    ) {
    }
}
