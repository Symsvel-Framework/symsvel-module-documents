<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/**
 * Pure planning result. No decoding, persistence, HTTP or authorization.
 * Input dimensions must be verified server-side and orientation-corrected.
 */
final readonly class ImageImportPlan
{
    public const CURRENT_VERSION = 1;

    /**
     * @param array<string,array{mode:'generate'|'original'|'disabled',width:int,height:int}> $variants
     * @param list<string> $insufficient
     */
    private function __construct(
        public array $variants,
        public array $insufficient,
        public ImageUsage $usage,
        public int $version,
    ) {}

    public static function forImage(
        ImagePolicy $policy, int $width, int $height, int $bytes,
        ?int $businessMaxBytes = null, ImageUsage $usage = ImageUsage::Gallery,
        int $version = self::CURRENT_VERSION,
    ): self {
        return match ($version) {
            1 => self::versionOne($policy,$width,$height,$bytes,$businessMaxBytes,$usage),
            default => throw new \InvalidArgumentException('documents.upload.invalid_image_policy'),
        };
    }

    /**
     * Historical v1 geometry and admission arithmetic. Do not change
     * semantics of this branch when introducing a later planning version.
     */
    private static function versionOne(
        ImagePolicy $policy, int $width, int $height, int $bytes,
        ?int $businessMaxBytes, ImageUsage $usage,
    ): self {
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
            ]], [], $usage, 1);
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
        return new self($variants, $insufficient, $usage, 1);
    }

    /**
     * @internal Separate worker output contract, NOT a persisted private
     * generation plan. All original-reference slots have identical geometry;
     * encode one fresh raster for the first such slot, no disabled outputs.
     */
    public function publicOriginalRepresentation(bool $confirmed): self
    {
        $this->assertConfirmed($confirmed);
        foreach ($this->variants as $slot=>$variant) {
            if ($variant['mode'] === 'original') {
                return new self([$slot=>[
                    'mode'=>'generate','width'=>$variant['width'],'height'=>$variant['height'],
                ]],[],$this->usage,$this->version);
            }
        }
        throw new \InvalidArgumentException('documents.upload.invalid_image_policy');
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
