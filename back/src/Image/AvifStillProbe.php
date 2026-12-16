<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/**
 * @internal Conservative AVIF item-container preflight, not an AV1 decoder.
 * A sequence declaration blocks still processing, even without a valid track.
 * Still means a recognized item-based envelope without a sequence declaration
 * or top-level track. Item associations, extents, properties, AV1 bitstreams
 * and effective orientation require separate qualification.
 */
final class AvifStillProbe
{
    private const MAX_BYTES = 256 * 1024 * 1024;

    public function inspect(ImageContainerCursor $c, bool $orientationNeutral = false): ImageAnimation
    {
        if ($c->remaining() > self::MAX_BYTES) {
            return ImageAnimation::Indeterminate;
        }
        [$type, $length] = $this->box($c, $c->remaining());
        if ($type !== 'ftyp' || $length < 8 || $length % 4 !== 0) {
            return ImageAnimation::Indeterminate;
        }

        $major = $c->take(4);
        $c->skip(4); // minor version
        $still = $major === 'avif';
        $sequence = $major === 'avis';
        for ($left = $length - 8; $left > 0; $left -= 4) {
            $brand = $c->take(4);
            $still = $still || $brand === 'avif';
            $sequence = $sequence || $brand === 'avis';
        }
        if ($sequence) {
            return ImageAnimation::Animated;
        }
        // Do not infer the effective decoder source from compatible brands
        // alone when the major brand is outside the qualified subset.
        if (!$still || $major !== 'avif') {
            return ImageAnimation::Indeterminate;
        }

        $meta = false;
        $data = false;
        while ($c->remaining() > 0) {
            [$type, $length] = $this->box($c, $c->remaining());
            switch ($type) {
                case 'meta':
                    if ($meta || !$this->meta($c, $length, $orientationNeutral)) {
                        return ImageAnimation::Indeterminate;
                    }
                    $meta = true;
                    break;
                case 'mdat':
                    $data = $data || $length > 0;
                    $c->skip($length);
                    break;
                case 'free':
                case 'skip':
                    $c->skip($length);
                    break;
                default:
                    // moov/moof, duplicate ftyp, unknown/UUID boxes, etc.
                    // A track without a sequence declaration is ambiguous,
                    // not evidence of an actual number of frames.
                    return ImageAnimation::Indeterminate;
            }
        }

        // This subset expects an external media-data box in the same file.
        // idat-only files remain unqualified, not malformed by definition.
        return $meta && $data ? ImageAnimation::Still : ImageAnimation::Indeterminate;
    }

    private function meta(ImageContainerCursor $c, int $length, bool $orientationNeutral): bool
    {
        if ($length < 4 || $c->take(4) !== "\0\0\0\0") {
            return false;
        }

        $seen = [];
        $primary = null;
        $items = [];
        $properties = [];
        $associations = [];
        $references = [];
        $neutral = new AvifNeutralProperties();
        for ($left = $length - 4; $left > 0;) {
            [$type, $payload] = $this->box($c, $left);
            $left -= $payload + 8;
            if ($type === 'free' || $type === 'skip') {
                $c->skip($payload);
                continue;
            }
            if (isset($seen[$type]) || !in_array($type, ['hdlr', 'pitm', 'iloc', 'iinf', 'iprp', 'iref', 'idat'], true)) {
                return false;
            }
            $seen[$type] = true;
            if ($type === 'hdlr') {
                // FullBox, pre-defined, handler_type, reserved.
                if ($payload < 24) {
                    return false;
                }
                $head = $c->take(12);
                if (substr($head, 0, 4) !== "\0\0\0\0" || substr($head, 8, 4) !== 'pict') {
                    return false;
                }
                $payload -= 12;
            } elseif ($type === 'pitm') {
                if ($payload !== 6 && $payload !== 8) {
                    return false;
                }
                $head = $c->take($payload);
                $version = ord($head[0]);
                if (substr($head, 1, 3) !== "\0\0\0"
                    || !($version === 0 && $payload === 6 || $version === 1 && $payload === 8)) {
                    return false;
                }
                $id = unpack($version === 0 ? 'n' : 'N', $head, 4)[1];
                if ($id === 0) {
                    return false;
                }
                $primary = $id;
                $payload = 0;
            } elseif ($orientationNeutral && $type === 'iinf') {
                $items = $neutral->items($c, $payload);
                $payload = 0;
            } elseif ($orientationNeutral && $type === 'iprp') {
                [$properties, $associations] = $neutral->properties($c, $payload);
                $payload = 0;
            } elseif ($orientationNeutral && $type === 'iref') {
                $references = $neutral->references($c, $payload);
                $payload = 0;
            } elseif ($type !== 'idat' && $payload < 4) {
                return false;
            }
            $c->skip($payload);
        }

        // A primary image can have tiles, alpha or other auxiliary items.
        // Do not count iinf items as frames; their links are not parsed here.
        return isset($seen['hdlr'], $seen['pitm'], $seen['iloc'], $seen['iinf'], $seen['iprp'])
            && (!$orientationNeutral || $neutral->qualifies($primary, $items, $properties, $associations, $references));
    }

    /** @return array{string,int} box type and payload bytes within its parent */
    private function box(ImageContainerCursor $c, int $parentRemaining): array
    {
        return AvifNeutralProperties::box($c, $parentRemaining);
    }
}
