<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/**
 * Pure planning result. No decoding, persistence, HTTP or authorization.
 * Input dimensions must be verified server-side and orientation-corrected.
 */
final readonly class ImageImportPlan
{
    /**
     * @param array<string,array{mode:'generate'|'original'|'disabled',width:int,height:int}> $variants
     * @param list<string> $insufficient
     */
    private function __construct(
        public array $variants,
        public array $insufficient,
        public ImageUsage $usage,
    ) {}

    public static function forImage(ImagePolicy $policy, int $width, int $height, int $bytes, ?int $businessMaxBytes = null, ImageUsage $usage = ImageUsage::Gallery): self
    {
        if ($width < 1 || $height < 1 || $bytes < 1 || ($businessMaxBytes !== null && $businessMaxBytes < 1)) {
            throw new \InvalidArgumentException('documents.upload.invalid_image');
        }
        if ($bytes > min($policy->maxBytes, $businessMaxBytes ?? $policy->maxBytes)) {
            throw new \InvalidArgumentException('documents.upload.too_large');
        }
        if ($width > $policy->maxWidth || $height > $policy->maxHeight) {
            throw new \InvalidArgumentException('documents.upload.image_dimensions');
        }

        if ($usage === ImageUsage::Cover) {
            // Width is a ceiling, not a required minimum. No fixed aspect
            // ratio or warning for a smaller original. The cover slot is
            // scoped by usage and never aliases a gallery-cover generation.
            $targetWidth = min($width, $policy->coverMaxWidth);
            $targetHeight = max(1, intdiv($height * $targetWidth, $width));
            return new self(['cover'=>[
                'mode'=>$targetWidth === $width ? 'original' : 'generate',
                'width'=>$targetWidth,
                'height'=>$targetHeight,
            ]], [], $usage);
        }

        $variants = [];
        $insufficient = [];
        foreach (ImagePolicy::PRESETS as $name) {
            $preset = $policy->preset($name);
            if (!$preset['active']) {
                // A disabled preset is not a usable variant, even if old
                // physical generations still exist for explicit cleanup.
                $variants[$name] = ['mode'=>'disabled','width'=>0,'height'=>0];
                continue;
            }
            if ($width < $preset['width'] || $height < $preset['height']) {
                // Strict minimum on both axes, never crop or upscale.
                $insufficient[] = $name;
                $variants[$name] = ['mode'=>'original','width'=>$width,'height'=>$height];
                continue;
            }
            // Fit inside the requested rectangle with integer arithmetic.
            if ($preset['width'] * $height <= $preset['height'] * $width) {
                $targetWidth = $preset['width'];
                $targetHeight = max(1, intdiv($height * $targetWidth, $width));
            } else {
                $targetHeight = $preset['height'];
                $targetWidth = max(1, intdiv($width * $targetHeight, $height));
            }
            $variants[$name] = [
                'mode'=>($targetWidth === $width && $targetHeight === $height) ? 'original' : 'generate',
                'width'=>$targetWidth,
                'height'=>$targetHeight,
            ];
        }
        return new self($variants, $insufficient, $usage);
    }

    public function requiresConfirmation(): bool
    {
        return $this->insufficient !== [];
    }

    /** A hard limit cannot be bypassed; only a successfully planned warning can be confirmed. */
    public function assertConfirmed(bool $confirmed): void
    {
        if ($this->requiresConfirmation() && !$confirmed) {
            throw new \DomainException('documents.upload.image_confirmation_required');
        }
    }
}
