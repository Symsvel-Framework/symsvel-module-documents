<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use SymSvel\Module\Documents\Upload\PreparedUpload;

/**
 * @internal Preliminary admission from actual prepared bytes, not client
 * dimensions. Run native parsing in the bounded worker. Not a decoded-image
 * proof, storage authorization or independent publication decision.
 */
final readonly class ImageAdmission
{
    private function __construct(
        public ImageHeader $header,
        public ImageOrientation $orientation,
        public ImageImportPlan $plan,
        public int $width,
        public int $height,
    ) {}

    public static function inspect(
        PreparedUpload $source,
        ImagePolicy $policy,
        ImageDecodeBudget $budget,
        ?int $businessMaxBytes = null,
        ImageUsage $usage = ImageUsage::Gallery,
    ): self {
        $header = (new ImageHeaderProbe())->inspect($source, $policy, $budget->maxPixels, $businessMaxBytes);
        $budget->assertFits($header, $source->size, PhpMemoryHeadroom::current());
        $orientation = (new ImageOrientationProbe())->inspect($source);
        $dimensions = $orientation->dimensions($header, $policy);
        $plan = ImageImportPlan::forImage($policy, $dimensions['width'], $dimensions['height'], $source->size, $businessMaxBytes, $usage);

        return new self($header, $orientation, $plan, $dimensions['width'], $dimensions['height']);
    }
}
