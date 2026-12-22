<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

use SymSvel\Module\Documents\Upload\PreparedUpload;

/**
 * Conservative animation preflight for PNG/APNG, GIF, WebP and conservative JPEG/AVIF subsets.
 * No pixel decoding, payload/CRC integrity validation or publication authority.
 * Positive animation evidence prevents still processing even if malformed.
 * Unsupported containers, ambiguous framing and exhausted budgets fail closed.
 */
final class ImageAnimationProbe
{
    public function inspect(PreparedUpload $upload): ImageAnimation
    {
        return $this->classify($upload, false);
    }

    /**
     * Stricter subset for non-JPEG orientation admission. An indeterminate
     * result may also mean that orientation metadata is not qualified.
     * Never assume that the ordinary Still result establishes orientation.
     */
    public function inspectOrientationNeutral(PreparedUpload $upload): ImageAnimation
    {
        return $this->classify($upload, true);
    }

    private function classify(PreparedUpload $upload, bool $orientationNeutral): ImageAnimation
    {
        $stream = $upload->stream();
        try {
            if (!in_array($upload->mimeType, ['image/png', 'image/gif', 'image/webp', 'image/jpeg', 'image/avif'], true)) {
                return ImageAnimation::Indeterminate;
            }
            $cursor = new ImageContainerCursor($stream, $upload->size);
            $result = match ($upload->mimeType) {
                'image/png' => $this->png($cursor, $orientationNeutral),
                'image/gif' => $this->gif($cursor),
                'image/webp' => $this->webp($cursor, $orientationNeutral),
                'image/jpeg' => (new JpegStillProbe())->inspect($cursor),
                'image/avif' => (new AvifStillProbe())->inspect($cursor, $orientationNeutral),
                default => ImageAnimation::Indeterminate,
            };
            if ($orientationNeutral && $result === ImageAnimation::Still
                && $upload->mimeType === 'image/jpeg') {
                return ImageAnimation::Indeterminate;
            }
            return $result;
        } catch (\UnexpectedValueException) {
            return ImageAnimation::Indeterminate;
        } finally {
            $upload->stream();
        }
    }

    private function png(ImageContainerCursor $c, bool $orientationNeutral): ImageAnimation
    {
        if ($c->take(8) !== "\x89PNG\r\n\x1A\n") {
            return ImageAnimation::Indeterminate;
        }
        $first = true;
        $data = false;
        $seenIdat = false;
        $width = $height = 0;
        $metadata = [];
        while ($c->remaining() > 0) {
            $header = $c->take(8);
            $length = unpack('N', $header)[1];
            $type = substr($header, 4);
            if ($length > 0x7FFFFFFF || $length > $c->remaining() - 4
                || !preg_match('/\A[A-Za-z]{4}\z/D', $type)) {
                return ImageAnimation::Indeterminate;
            }
            if ($first) {
                if ($type !== 'IHDR' || $length !== 13) {
                    return ImageAnimation::Indeterminate;
                }
                $first = false;
                if ($orientationNeutral) {
                    $dimensions = unpack('Nwidth/Nheight', $c->take(8));
                    $width = $dimensions['width'];
                    $height = $dimensions['height'];
                    $c->skip(9); // remaining IHDR payload and CRC
                    continue;
                }
            } elseif ($type === 'IHDR') {
                return ImageAnimation::Indeterminate;
            }
            if (in_array($type, ['acTL', 'fcTL', 'fdAT'], true)) {
                return ImageAnimation::Animated;
            }
            // Qualify only the bounded, demonstrably neutral PNG capture profile.
            if ($orientationNeutral && in_array($type, ['eXIf', 'iTXt'], true)) {
                if ($seenIdat || isset($metadata[$type]) || $length < 1
                    || $length > PngCaptureMetadata::MAX_BYTES) {
                    return ImageAnimation::Indeterminate;
                }
                $payload = '';
                for ($remaining = $length; $remaining > 0; $remaining -= $size) {
                    $size = min(32, $remaining);
                    $payload .= $c->take($size);
                }
                if ($c->take(4) !== hash('crc32b', $type.$payload, true)
                    || !PngCaptureMetadata::isNeutral($type, $payload, $width, $height)) {
                    return ImageAnimation::Indeterminate;
                }
                $metadata[$type] = true;
                continue;
            }

            // Other text, EXIF/XMP profiles and unknown chunks remain unqualified.
            if ($orientationNeutral && !in_array($type, [
                'IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'cHRM', 'gAMA',
                'iCCP', 'sBIT', 'sRGB', 'bKGD', 'hIST', 'pHYs', 'sPLT',
                'tIME', 'cICP', 'mDCV', 'cLLI',
            ], true)) {
                return ImageAnimation::Indeterminate;
            }
            if ($type === 'IEND') {
                $c->skip(4);
                return $length === 0 && $data && $c->remaining() === 0
                    ? ImageAnimation::Still : ImageAnimation::Indeterminate;
            }
            if ($type === 'IDAT') {
                $seenIdat = true;
                $data = $data || $length > 0;
            } elseif (ctype_upper($type[0]) && !in_array($type, ['IHDR', 'PLTE'], true)) {
                return ImageAnimation::Indeterminate;
            }
            $c->skip($length + 4); // payload and CRC; integrity is a later gate.
        }
        return ImageAnimation::Indeterminate;
    }

    private function gif(ImageContainerCursor $c): ImageAnimation
    {
        $header = $c->take(13);
        if (!in_array(substr($header, 0, 6), ['GIF87a', 'GIF89a'], true)) {
            return ImageAnimation::Indeterminate;
        }
        $this->gifColorTable($c, ord($header[10]));
        $frames = 0;
        $ambiguous = false;
        while ($c->remaining() > 0) {
            switch (ord($c->take(1))) {
                case 0x3B: // trailer
                    return $frames === 1 && !$ambiguous && $c->remaining() === 0
                        ? ImageAnimation::Still : ImageAnimation::Indeterminate;
                case 0x2C: // image descriptor, optional local color table, LZW blocks
                    $descriptor = $c->take(9);
                    $this->gifColorTable($c, ord($descriptor[8]));
                    $codeSize = ord($c->take(1));
                    if ($codeSize < 2 || $codeSize > 8 || !$this->gifSubBlocks($c)) {
                        return ImageAnimation::Indeterminate;
                    }
                    if (++$frames >= 2) {
                        return ImageAnimation::Animated;
                    }
                    break;
                case 0x21: // extension
                    $label = ord($c->take(1));
                    if ($label === 0xF9) {
                        if (ord($c->take(1)) !== 4) {
                            return ImageAnimation::Indeterminate;
                        }
                        $c->skip(4);
                        if ($c->take(1) !== "\0") {
                            return ImageAnimation::Indeterminate;
                        }
                    } elseif ($label === 0xFE) {
                        $this->gifSubBlocks($c);
                    } elseif ($label === 0xFF || $label === 0x01) {
                        // Application and plain-text extensions may change
                        // presentation. Continue looking for positive evidence,
                        // but do not certify a single descriptor as still.
                        $ambiguous = true;
                        $expected = $label === 0xFF ? 11 : 12;
                        if (ord($c->take(1)) !== $expected) {
                            return ImageAnimation::Indeterminate;
                        }
                        $c->skip($expected);
                        $this->gifSubBlocks($c);
                    } else {
                        return ImageAnimation::Indeterminate;
                    }
                    break;
                default:
                    return ImageAnimation::Indeterminate;
            }
        }
        return ImageAnimation::Indeterminate;
    }

    private function gifColorTable(ImageContainerCursor $c, int $packed): void
    {
        if (($packed & 0x80) !== 0) {
            $c->skip(3 * (1 << (($packed & 7) + 1)));
        }
    }

    private function gifSubBlocks(ImageContainerCursor $c): bool
    {
        $present = false;
        while (($length = ord($c->take(1))) !== 0) {
            $c->skip($length);
            $present = true;
        }
        return $present;
    }

    private function webp(ImageContainerCursor $c, bool $orientationNeutral): ImageAnimation
    {
        $header = $c->take(12);
        if (substr($header, 0, 4) !== 'RIFF' || substr($header, 8, 4) !== 'WEBP'
            || unpack('V', $header, 4)[1] !== $c->remaining() + 4) {
            return ImageAnimation::Indeterminate;
        }
        $first = true;
        $image = false;
        $extended = false;
        while ($c->remaining() > 0) {
            $header = $c->take(8);
            $type = substr($header, 0, 4);
            $length = unpack('V', $header, 4)[1];
            $padding = $length & 1;
            if ($length > $c->remaining() - $padding) {
                return ImageAnimation::Indeterminate;
            }
            if ($type === 'ANIM' || $type === 'ANMF') {
                return ImageAnimation::Animated;
            }
            if ($orientationNeutral && in_array($type, ['EXIF', 'XMP '], true)) {
                return ImageAnimation::Indeterminate;
            }
            if ($type === 'VP8X') {
                if (!$first || $length !== 10) {
                    return ImageAnimation::Indeterminate;
                }
                $flags = ord($c->take(1));
                if (($flags & 0x02) !== 0) {
                    return ImageAnimation::Animated;
                }
                if (($flags & 0xC1) !== 0 || ($orientationNeutral && ($flags & 0x0C) !== 0)) {
                    return ImageAnimation::Indeterminate;
                }
                $extended = true;
                $c->skip(9);
            } elseif ($type === 'VP8 ' || $type === 'VP8L') {
                if ($image || $length === 0) {
                    return ImageAnimation::Indeterminate;
                }
                $image = true;
                $c->skip($length);
            } elseif ($extended && in_array($type, ['ICCP', 'ALPH', 'EXIF', 'XMP '], true)) {
                $c->skip($length);
            } else {
                // Unknown chunks and non-extended metadata remain unqualified.
                return ImageAnimation::Indeterminate;
            }
            if ($padding !== 0 && $c->take(1) !== "\0") {
                return ImageAnimation::Indeterminate;
            }
            $first = false;
        }
        return $image ? ImageAnimation::Still : ImageAnimation::Indeterminate;
    }
}
