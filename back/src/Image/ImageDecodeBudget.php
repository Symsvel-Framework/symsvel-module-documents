<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/**
 * Preliminary arithmetic admission filter, not an actual decoder memory cap.
 * No pixel allocations. Limits are trusted server inputs, never client options
 * or values derived solely from the editable image policy.
 */
final readonly class ImageDecodeBudget
{
    // Provisional accounting model: four full-size RGBA-equivalent buffers,
    // two copies of the compressed input and fixed codec/workspace allowance.
    // Requires empirical qualification against native RSS and CPU limits.
    public const BYTES_PER_PIXEL = 16;
    public const SOURCE_COPIES = 2;
    public const FIXED_BYTES = 16 * 1024 * 1024;

    public function __construct(
        public int $maxPixels,
        public int $maxWorkingBytes,
    ) {
        if ($maxPixels < 1 || $maxWorkingBytes < 1) {
            throw new \InvalidArgumentException('documents.upload.invalid_image_policy');
        }
    }

    /**
     * Return the accounted working bytes only if both technical and PHP
     * budgets permit the estimate. Null headroom must mean explicitly
     * unlimited PHP memory_limit; the technical limit still applies.
     * Raw dimensions suffice for pixel accounting because rotation preserves
     * pixel count. They do not establish that the image is valid or still.
     */
    public function assertFits(ImageHeader $header, int $sourceBytes, ?int $phpHeadroomBytes): int
    {
        if ($header->rawWidth < 1 || $header->rawHeight < 1 || $sourceBytes < 1) {
            throw new \InvalidArgumentException('documents.upload.invalid_image');
        }
        if ($phpHeadroomBytes !== null && $phpHeadroomBytes < 0) {
            throw new \RuntimeException('documents.upload.image_memory_unavailable');
        }
        if ($header->rawWidth > intdiv($this->maxPixels, $header->rawHeight)) {
            throw new \InvalidArgumentException('documents.upload.image_pixels');
        }
        $pixels = $header->rawWidth * $header->rawHeight;
        $limit = min($this->maxWorkingBytes, $phpHeadroomBytes ?? $this->maxWorkingBytes);
        if ($limit < self::FIXED_BYTES) {
            throw new \InvalidArgumentException('documents.upload.image_memory');
        }

        // Divide before multiplying and subtract only within the remaining
        // budget. Even PHP_INT_MAX inputs cannot promote arithmetic to float.
        $remaining = $limit - self::FIXED_BYTES;
        if ($sourceBytes > intdiv($remaining, self::SOURCE_COPIES)) {
            throw new \InvalidArgumentException('documents.upload.image_memory');
        }
        $remaining -= $sourceBytes * self::SOURCE_COPIES;
        if ($pixels > intdiv($remaining, self::BYTES_PER_PIXEL)) {
            throw new \InvalidArgumentException('documents.upload.image_memory');
        }
        $remaining -= $pixels * self::BYTES_PER_PIXEL;

        return $limit - $remaining;
    }
}
