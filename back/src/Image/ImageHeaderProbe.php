<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use SymSvel\Module\Documents\Upload\PreparedUpload;

/**
 * Bounded, preliminary header inspection of an already staged upload.
 * Never decodes pixels, verifies animation/orientation, or authorizes storage.
 * A successful result MUST NOT be accepted as proof of a valid image.
 */
final class ImageHeaderProbe
{
    public const MAX_HEADER_BYTES = 1024 * 1024;

    private const TYPES = [
        'image/jpeg' => IMAGETYPE_JPEG,
        'image/png' => IMAGETYPE_PNG,
        'image/gif' => IMAGETYPE_GIF,
        'image/webp' => IMAGETYPE_WEBP,
        'image/avif' => IMAGETYPE_AVIF,
    ];

    /**
     * maxPixels is a mandatory trusted technical budget, not a client option.
     * Raw dimensions can be transposed by orientation. Check the sorted axes
     * here; exact oriented limits remain mandatory after orientation analysis.
     */
    public function inspect(
        PreparedUpload $upload,
        ImagePolicy $policy,
        int $maxPixels,
        ?int $businessMaxBytes = null,
    ): ImageHeader {
        if ($maxPixels < 1 || ($businessMaxBytes !== null && $businessMaxBytes < 1)) {
            throw new \InvalidArgumentException('documents.upload.invalid_image_policy');
        }
        if ($upload->size < 1) {
            throw new \InvalidArgumentException('documents.upload.invalid_image');
        }
        if ($upload->size > min($policy->maxBytes, $businessMaxBytes ?? $policy->maxBytes)) {
            throw new \InvalidArgumentException('documents.upload.too_large');
        }
        $type = self::TYPES[$upload->mimeType] ?? null;
        if ($type === null) {
            throw new \InvalidArgumentException('documents.upload.disallowed_type');
        }

        $stream = $upload->stream();
        try {
            $stat = fstat($stream);
            if ($stat === false || $stat['size'] !== $upload->size) {
                throw new \RuntimeException('documents.upload.read_failed');
            }
            $length = min($upload->size, self::MAX_HEADER_BYTES);
            $prefix = stream_get_contents($stream, $length);
            if ($prefix === false || strlen($prefix) !== $length) {
                throw new \RuntimeException('documents.upload.read_failed');
            }

            // Native header reader only; never load the complete file into PHP
            // memory merely to discover dimensions. Large or unsupported
            // header layouts fail closed rather than extending the read.
            $header = @getimagesizefromstring($prefix);
            if ($header === false || ($header[2] ?? null) !== $type
                || ($header['mime'] ?? null) !== $upload->mimeType
                || !is_int($header[0] ?? null) || !is_int($header[1] ?? null)
                || $header[0] < 1 || $header[1] < 1) {
                throw new \InvalidArgumentException('documents.upload.invalid_image');
            }
            [$width, $height] = $header;
            if (max($width, $height) > max($policy->maxWidth, $policy->maxHeight)
                || min($width, $height) > min($policy->maxWidth, $policy->maxHeight)) {
                throw new \InvalidArgumentException('documents.upload.image_dimensions');
            }
            // Avoid multiplication overflow even for malicious container fields.
            if ($width > intdiv($maxPixels, $height)) {
                throw new \InvalidArgumentException('documents.upload.image_pixels');
            }

            return new ImageHeader($upload->mimeType, $width, $height);
        } finally {
            // PreparedUpload retains ownership and remains reusable.
            $upload->stream();
        }
    }
}
