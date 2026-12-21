<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/** Native feature inventory, not evidence that an untrusted image is safe. */
final class GdCapabilities
{
    private const CODECS = [
        'image/jpeg' => ['imagecreatefromjpeg', 'imagejpeg', 'JPEG Support', 'JPEG Support'],
        'image/png' => ['imagecreatefrompng', 'imagepng', 'PNG Support', 'PNG Support'],
        'image/gif' => ['imagecreatefromgif', 'imagegif', 'GIF Read Support', 'GIF Create Support'],
        'image/webp' => ['imagecreatefromwebp', 'imagewebp', 'WebP Support', 'WebP Support'],
        'image/avif' => ['imagecreatefromavif', 'imageavif', 'AVIF Support', 'AVIF Support'],
    ];

    /** @return array<string,array{decode:bool,encode:bool}> */
    public function inventory(): array
    {
        $info = function_exists('gd_info') ? gd_info() : [];
        $result = [];
        foreach (self::CODECS as $mime => [$decoder, $encoder, $read, $write]) {
            $result[$mime] = [
                'decode' => ($info[$read] ?? false) === true && function_exists($decoder),
                'encode' => ($info[$write] ?? false) === true && function_exists($encoder),
            ];
        }
        return $result;
    }

    public function exifAvailable(): bool
    {
        return function_exists('exif_read_data');
    }
}
