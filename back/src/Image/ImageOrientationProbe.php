<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use SymSvel\Module\Documents\Upload\PreparedUpload;

/**
 * Preliminary orientation admission, after bounded header/resource checks.
 * Not a binary integrity, color-management or decoder-confinement guarantee.
 */
final readonly class ImageOrientationProbe
{
    public function __construct(
        private ImageAnimationProbe $animation = new ImageAnimationProbe(),
        private JpegOrientationProbe $jpeg = new JpegOrientationProbe(),
    ) {
    }

    public function inspect(PreparedUpload $upload): ImageOrientation
    {
        if ($upload->mimeType === 'image/jpeg') {
            $this->animation->inspect($upload)->assertStill();
            return $this->jpeg->inspect($upload);
        }

        $result = $this->animation->inspectOrientationNeutral($upload);
        if ($result === ImageAnimation::Animated) {
            $result->assertStill();
        }
        if ($result !== ImageAnimation::Still) {
            throw new \InvalidArgumentException('documents.upload.invalid_image_orientation');
        }
        return ImageOrientation::Normal;
    }
}
