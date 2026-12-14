<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use SymSvel\Module\Documents\Upload\PreparedUpload;

/**
 * Preliminary JPEG IFD0 inspection. Scans only the bounded initial marker
 * sequence, then delegates EXIF interpretation to PHP. Not full JPEG validation:
 * later scans, XMP, multi-picture containers and decoder agreement need separate
 * qualification before this result may authorize generation.
 */
final class JpegOrientationProbe
{
    public function inspect(PreparedUpload $upload): ImageOrientation
    {
        if ($upload->mimeType !== 'image/jpeg') {
            throw new \InvalidArgumentException('documents.upload.disallowed_type');
        }
        if (!function_exists('exif_read_data')) {
            throw new \RuntimeException('documents.upload.image_codec_unavailable');
        }
        $stream = $upload->stream();
        try {
            $length = min($upload->size, ImageHeaderProbe::MAX_HEADER_BYTES);
            $stat = fstat($stream);
            if ($length < 2 || $stat === false || $stat['size'] !== $upload->size) {
                throw new \InvalidArgumentException('documents.upload.invalid_image');
            }
            $prefix = stream_get_contents($stream, $length);
            if ($prefix === false || strlen($prefix) !== $length) {
                throw new \RuntimeException('documents.upload.read_failed');
            }
            if (!$this->hasExifBeforeScan($prefix)) {
                return ImageOrientation::Normal;
            }

            // Do not hand the unbounded source to EXIF. The first scan marker
            // has already been found inside this prefix. Native parsing errors
            // are not interpreted as "no orientation".
            $bounded = fopen('php://temp', 'w+b');
            if ($bounded === false) {
                throw new \RuntimeException('documents.upload.stage_failed');
            }
            try {
                if (fwrite($bounded, $prefix) !== strlen($prefix) || !rewind($bounded)) {
                    throw new \RuntimeException('documents.upload.stage_failed');
                }
                $warned = false;
                set_error_handler(static function () use (&$warned): bool {
                    $warned = true;
                    return true;
                }, E_WARNING | E_NOTICE);
                try {
                    $metadata = exif_read_data($bounded, 'IFD0', true, false);
                } finally {
                    restore_error_handler();
                }
                if ($warned || !is_array($metadata)) {
                    throw new \InvalidArgumentException('documents.upload.invalid_image_orientation');
                }
                $value = $metadata['IFD0']['Orientation'] ?? 1;
                if (!is_int($value) || ($orientation = ImageOrientation::tryFrom($value)) === null) {
                    throw new \InvalidArgumentException('documents.upload.invalid_image_orientation');
                }
                return $orientation;
            } finally {
                fclose($bounded);
            }
        } finally {
            $upload->stream();
        }
    }

    /** Only inspect JPEG marker framing; PHP owns TIFF/EXIF interpretation. */
    private function hasExifBeforeScan(string $prefix): bool
    {
        $size = strlen($prefix);
        if (!str_starts_with($prefix, "\xFF\xD8")) {
            throw new \InvalidArgumentException('documents.upload.invalid_image');
        }
        $offset = 2;
        $found = false;
        while ($offset < $size) {
            if ($prefix[$offset++] !== "\xFF") {
                break;
            }
            while ($offset < $size && $prefix[$offset] === "\xFF") {
                ++$offset;
            }
            if ($offset >= $size) {
                break;
            }
            $marker = ord($prefix[$offset++]);
            // Standalone TEM is permitted; restart/SOI/EOI and stuffing
            // before the first scan are not supported in this preflight.
            if ($marker === 0x01) {
                continue;
            }
            if ($marker === 0 || ($marker >= 0xD0 && $marker <= 0xD9) || $offset + 2 > $size) {
                break;
            }
            $length = unpack('n', $prefix, $offset)[1];
            if ($length < 2 || $length > $size - $offset) {
                break;
            }
            if ($marker === 0xDA) {
                return $found;
            }
            if ($marker === 0xE1) {
                // EXIF is the only qualified APP1 form. XMP (including
                // extended XMP) or unknown APP1 data may disagree with IFD0.
                if ($length < 8 || substr($prefix, $offset + 2, 6) !== "Exif\0\0" || $found) {
                    throw new \InvalidArgumentException('documents.upload.invalid_image_orientation');
                }
                $found = true;
            }
            $offset += $length;
        }

        // Do not assume normal orientation when the scan header could not
        // be reached within the bounded prefix.
        throw new \InvalidArgumentException('documents.upload.invalid_image_orientation');
    }
}
