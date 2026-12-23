<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/**
 * Pixel-only transformation of an already decoded, budgeted raster.
 * May mutate the supplied GD raster; callers must retain no other reference
 * to its previous orientation. Never reads or writes an original document.
 * Must run within the future bounded decoder process, not directly on uploads.
 */
final class GdImageOrienter
{
    public function apply(\GdImage $image, ImageOrientation $orientation): \GdImage
    {
        if (!imageistruecolor($image) && !imagepalettetotruecolor($image)) {
            throw new \RuntimeException('documents.upload.invalid_image');
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);

        $flip = match ($orientation) {
            ImageOrientation::MirrorHorizontal, ImageOrientation::Transpose, ImageOrientation::Transverse => IMG_FLIP_HORIZONTAL,
            ImageOrientation::MirrorVertical => IMG_FLIP_VERTICAL,
            ImageOrientation::Rotate180 => IMG_FLIP_BOTH,
            default => null,
        };
        if ($flip !== null && !imageflip($image, $flip)) {
            throw new \RuntimeException('documents.upload.invalid_image');
        }

        $degrees = match ($orientation) {
            ImageOrientation::Transpose, ImageOrientation::Rotate90CounterClockwise => 90,
            ImageOrientation::Rotate90Clockwise, ImageOrientation::Transverse => -90,
            default => 0,
        };
        if ($degrees === 0) {
            return $image;
        }
        $background = imagecolorallocatealpha($image, 0, 0, 0, 127);
        if ($background === false) {
            throw new \RuntimeException('documents.upload.invalid_image');
        }
        $rotated = imagerotate($image, $degrees, $background);
        if (!$rotated instanceof \GdImage) {
            throw new \RuntimeException('documents.upload.invalid_image');
        }
        imagealphablending($rotated, false);
        imagesavealpha($rotated, true);
        return $rotated;
    }
}
