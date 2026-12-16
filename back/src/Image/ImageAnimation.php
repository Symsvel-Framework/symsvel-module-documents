<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/** Conservative container inspection result; not a decoded-image proof. */
enum ImageAnimation: string
{
    case Still = 'still';
    case Animated = 'animated';
    case Indeterminate = 'indeterminate';

    public function assertStill(): void
    {
        if ($this === self::Animated) {
            throw new \DomainException('documents.upload.image_animation');
        }
        if ($this !== self::Still) {
            throw new \DomainException('documents.upload.image_animation_indeterminate');
        }
    }
}
