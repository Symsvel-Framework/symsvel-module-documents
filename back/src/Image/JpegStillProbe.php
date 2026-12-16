<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/**
 * @internal Conservative JPEG single-codestream framing, not a decoder.
 * Supports SOF0/SOF2 and multiple scans of one frame. Unknown coding modes,
 * non-ICC APP2, late application metadata and trailing bytes are unqualified.
 */
final class JpegStillProbe
{
    private const MAX_BYTES = 256 * 1024 * 1024;

    public function inspect(ImageContainerCursor $c): ImageAnimation
    {
        if ($c->remaining() > self::MAX_BYTES || $c->take(2) !== "\xFF\xD8") {
            return ImageAnimation::Indeterminate;
        }

        $frame = false;
        $scanSeen = false;
        $inScan = false;
        while ($c->remaining() > 0) {
            if ($inScan) {
                $c->skipToJpegMarkerPrefix();
            } elseif ($c->take(1) !== "\xFF") {
                return ImageAnimation::Indeterminate;
            }
            do {
                $marker = ord($c->take(1));
            } while ($marker === 0xFF);

            // FF00 is entropy byte stuffing. Restart markers are standalone
            // inside a scan. Neither introduces a second picture.
            if ($inScan && ($marker === 0 || ($marker >= 0xD0 && $marker <= 0xD7))) {
                continue;
            }
            $inScan = false;
            if ($marker === 0xD9) {
                return $frame && $scanSeen && $c->remaining() === 0
                    ? ImageAnimation::Still : ImageAnimation::Indeterminate;
            }

            $app = $marker >= 0xE0 && $marker <= 0xEF;
            if (!in_array($marker, [0xC0, 0xC2, 0xC4, 0xDA, 0xDB, 0xDD, 0xFE], true) && !$app) {
                return ImageAnimation::Indeterminate;
            }
            $length = unpack('n', $c->take(2))[1];
            if ($length < 2 || $length - 2 > $c->remaining()) {
                return ImageAnimation::Indeterminate;
            }
            $payload = $length - 2;
            if ($marker === 0xC0 || $marker === 0xC2) {
                if ($frame || $scanSeen || $payload < 6) {
                    return ImageAnimation::Indeterminate;
                }
                $head = $c->take(6);
                $components = ord($head[5]);
                if (ord($head[0]) !== 8 || $components < 1 || $components > 4
                    || unpack('n', $head, 1)[1] === 0 || unpack('n', $head, 3)[1] === 0
                    || $payload !== 6 + 3 * $components) {
                    return ImageAnimation::Indeterminate;
                }
                $payload -= 6;
                $frame = true;
            } elseif ($marker === 0xDA) {
                if (!$frame || $payload < 4) {
                    return ImageAnimation::Indeterminate;
                }
                $components = ord($c->take(1));
                if ($components < 1 || $components > 4 || $payload !== 4 + 2 * $components) {
                    return ImageAnimation::Indeterminate;
                }
                --$payload;
                $scanSeen = true;
                $inScan = true;
            } elseif ($app) {
                // In particular, do not allow late EXIF to disagree with the
                // initial orientation probe. MPF and other APP2 applications
                // are not qualified as single pictures. ICC is opaque.
                if ($scanSeen) {
                    return ImageAnimation::Indeterminate;
                }
                if ($marker === 0xE2) {
                    if ($payload < 12 || $c->take(12) !== "ICC_PROFILE\0") {
                        return ImageAnimation::Indeterminate;
                    }
                    $payload -= 12;
                }
            }
            $c->skip($payload);
        }
        return ImageAnimation::Indeterminate;
    }
}
