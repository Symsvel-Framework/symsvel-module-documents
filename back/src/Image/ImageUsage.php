<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/** Trusted consuming-module choice, not a document's business relationship. */
enum ImageUsage: string
{
    case Gallery = 'gallery';
    case Cover = 'cover';
}
