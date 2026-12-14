<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/** EXIF IFD0 orientation, including mirrored variants. No pixel manipulation. */
enum ImageOrientation: int
{
    case Normal = 1;
    case MirrorHorizontal = 2;
    case Rotate180 = 3;
    case MirrorVertical = 4;
    case Transpose = 5;
    case Rotate90Clockwise = 6;
    case Transverse = 7;
    case Rotate90CounterClockwise = 8;

    public function swapsAxes(): bool
    {
        return $this->value >= 5;
    }

    /** @return array{width:int,height:int} */
    public function dimensions(ImageHeader $header, ImagePolicy $policy): array
    {
        $width = $this->swapsAxes() ? $header->rawHeight : $header->rawWidth;
        $height = $this->swapsAxes() ? $header->rawWidth : $header->rawHeight;
        if ($width < 1 || $height < 1) {
            throw new \InvalidArgumentException('documents.upload.invalid_image');
        }
        if ($width > $policy->maxWidth || $height > $policy->maxHeight) {
            throw new \InvalidArgumentException('documents.upload.image_dimensions');
        }

        return ['width' => $width, 'height' => $height];
    }
}
