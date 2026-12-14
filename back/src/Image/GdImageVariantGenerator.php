<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use SymSvel\Module\Documents\Upload\PreparedUpload;
use SymSvel\Module\Documents\Upload\UploadPreparer;
use SymSvel\Module\Documents\UploadPolicy;

/**
 * @internal Experimental raster generator. Production callers must execute
 * it inside a dedicated, resource-limited worker owning the processing lock.
 * No document persistence, business authorization or public projection.
 * A caller owns every returned PreparedUpload and must close it.
 */
final class GdImageVariantGenerator
{
    /** @return array{plan:ImageImportPlan,outputs:array<string,PreparedUpload>} */
    public function generate(
        PreparedUpload $source,
        ImagePolicy $policy,
        ImageDecodeBudget $budget,
        int $maxOutputBytes,
        bool $confirmed,
        ?int $businessMaxBytes = null,
        ImageUsage $usage = ImageUsage::Gallery,
    ): array {
        if ($maxOutputBytes < 1 || $maxOutputBytes > 256 * 1024 * 1024) {
            throw new \InvalidArgumentException('documents.upload.invalid_image_policy');
        }
        $header = (new ImageHeaderProbe())->inspect($source, $policy, $budget->maxPixels, $businessMaxBytes);
        $budget->assertFits($header, $source->size, PhpMemoryHeadroom::current());
        $orientation = (new ImageOrientationProbe())->inspect($source);
        $dimensions = $orientation->dimensions($header, $policy);
        $plan = ImageImportPlan::forImage($policy, $dimensions['width'], $dimensions['height'], $source->size, $businessMaxBytes, $usage);
        $plan->assertConfirmed($confirmed);

        // Experimental encoding policy, not a decision for public delivery.
        // GIF palette conversion after resampling would lose partial alpha;
        // encode a fixed GIF raster as PNG in this qualification prototype.
        $mime = $source->mimeType === 'image/gif' ? 'image/png' : $source->mimeType;
        $inventory = (new GdCapabilities())->inventory();
        if (!($inventory[$source->mimeType]['decode'] ?? false)
            || !($inventory[$mime]['encode'] ?? false) || !($inventory[$mime]['decode'] ?? false)) {
            throw new \RuntimeException('documents.upload.image_codec_unavailable');
        }

        $outputs = [];
        set_error_handler(static function (): never {
            // GD can emit warnings while returning a raster or true.
            // Treat native diagnostics as failure, not a usable result.
            throw new \RuntimeException('documents.upload.invalid_image');
        }, E_WARNING | E_NOTICE);
        try {
            $bytes = stream_get_contents($source->stream(), $source->size);
            if ($bytes === false || strlen($bytes) !== $source->size
                || !hash_equals($source->sha256, hash('sha256', $bytes))) {
                throw new \RuntimeException('documents.upload.invalid_image');
            }
            $raster = imagecreatefromstring($bytes);
            unset($bytes);
            $this->assertRaster($raster, $header->rawWidth, $header->rawHeight);
            $raster = (new GdImageOrienter())->apply($raster, $orientation);
            $this->assertRaster($raster, $dimensions['width'], $dimensions['height']);

            // No physical output for an exact or confirmed original reference
            // or for a disabled preset. Still decode to check the source.
            foreach ($plan->variants as $preset => $variant) {
                if ($variant['mode'] !== 'generate') {
                    continue;
                }
                $width = $variant['width'];
                $height = $variant['height'];
                $output = $this->resize($raster, $width, $height);
                try {
                    $outputs[$preset] = $this->encodeAndVerify($output, $preset, $mime, $maxOutputBytes, $width, $height);
                } finally {
                    unset($output);
                }
            }
            return ['plan'=>$plan, 'outputs'=>$outputs];
        } catch (\Throwable $error) {
            foreach ($outputs as $prepared) {
                $prepared->close();
            }
            throw $error;
        } finally {
            restore_error_handler();
            $source->stream();
        }
    }

    private function resize(\GdImage $source, int $width, int $height): \GdImage
    {
        if ($width < 1 || $height < 1 || $width > imagesx($source) || $height > imagesy($source)) {
            throw new \RuntimeException('documents.upload.invalid_image');
        }
        $target = imagecreatetruecolor($width, $height);
        if (!$target instanceof \GdImage) {
            throw new \RuntimeException('documents.upload.invalid_image');
        }
        imagealphablending($target, false);
        imagesavealpha($target, true);
        $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
        if ($transparent === false || !imagefill($target, 0, 0, $transparent)
            || !imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source))) {
            throw new \RuntimeException('documents.upload.invalid_image');
        }
        return $target;
    }

    private function encodeAndVerify(\GdImage $image, string $preset, string $mime, int $limit, int $width, int $height): PreparedUpload
    {
        $temporary = tmpfile();
        if ($temporary === false) {
            throw new \RuntimeException('documents.upload.stage_failed');
        }
        $prepared = null;
        try {
            $path = stream_get_meta_data($temporary)['uri'];
            if (!chmod($path, 0600)) {
                throw new \RuntimeException('documents.upload.stage_failed');
            }
            // Temporary files, no supplied filenames, no copied metadata.
            // Quality settings are preliminary benchmark values, not Settings.
            $encoded = match ($mime) {
                'image/jpeg' => imagejpeg($image, $path, 85),
                'image/png' => imagepng($image, $path, 3),
                'image/webp' => imagewebp($image, $path, 80),
                'image/avif' => imageavif($image, $path, 45, 8),
                default => false,
            };
            $stat = fstat($temporary);
            if (!$encoded || $stat === false || $stat['size'] < 1) {
                throw new \RuntimeException('documents.upload.invalid_image');
            }
            if ($stat['size'] > $limit) {
                throw new \RuntimeException('documents.upload.image_variant_too_large');
            }
            if (!rewind($temporary)) {
                throw new \RuntimeException('documents.upload.read_failed');
            }
            $extension = substr($mime, 6);
            $prepared = (new UploadPreparer())->prepareStream($temporary, $preset.'.'.$extension, new UploadPolicy($limit, [$mime=>$extension]));
            $bytes = stream_get_contents($prepared->stream(), $prepared->size);
            if ($bytes === false || strlen($bytes) !== $prepared->size) {
                throw new \RuntimeException('documents.upload.invalid_image');
            }
            $info = getimagesizefromstring($bytes);
            if ($info === false || $info[0] !== $width || $info[1] !== $height || $info['mime'] !== $mime) {
                throw new \RuntimeException('documents.upload.invalid_image');
            }
            $decoded = imagecreatefromstring($bytes);
            unset($bytes);
            $this->assertRaster($decoded, $width, $height);
            unset($decoded);
            $prepared->stream();
            return $prepared;
        } catch (\Throwable $error) {
            $prepared?->close();
            throw $error;
        } finally {
            fclose($temporary);
        }
    }

    private function assertRaster(mixed $raster, int $width, int $height): void
    {
        if (!$raster instanceof \GdImage || imagesx($raster) !== $width || imagesy($raster) !== $height) {
            throw new \RuntimeException('documents.upload.invalid_image');
        }
    }
}
