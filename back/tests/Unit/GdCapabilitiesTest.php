<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\GdCapabilities;

final class GdCapabilitiesTest extends TestCase
{
    public function testInventoryReflectsNativeFunctionsAndAdvertisedCodecsCanRoundTrip(): void
    {
        $capabilities = new GdCapabilities();
        self::assertSame(function_exists('exif_read_data'), $capabilities->exifAvailable());
        $inventory = $capabilities->inventory();
        $required = getenv('SYMSVEL_DOCUMENTS_QUALIFY_GD') === '1';
        if ($required) {
            self::assertTrue($capabilities->exifAvailable());
            foreach (['image/jpeg', 'image/png', 'image/gif', 'image/webp'] as $mime) {
                self::assertSame(['decode'=>true,'encode'=>true], $inventory[$mime], $mime);
            }
        }
        self::assertSame(['image/jpeg','image/png','image/gif','image/webp','image/avif'], array_keys($inventory));
        foreach ($inventory as $mime => $support) {
            if (!$support['decode'] || !$support['encode']) {
                continue;
            }
            $extension = substr($mime, 6);
            $encoder = 'image'.$extension;
            $image = imagecreatetruecolor(3, 2);
            $color = imagecolorallocate($image, 200, 30, 70);
            imagefill($image, 0, 0, $color);
            ob_start();
            try {
                self::assertTrue($encoder($image), $mime);
                $bytes = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            self::assertIsString($bytes);
            self::assertNotSame('', $bytes);
            self::assertSame($mime, getimagesizefromstring($bytes)['mime']);
            $decoded = imagecreatefromstring($bytes);
            self::assertInstanceOf(\GdImage::class, $decoded, $mime);
            self::assertSame(3, imagesx($decoded));
            self::assertSame(2, imagesy($decoded));
        }
    }

    public function testAnimatedGifDecoderDoesNotPreserveFrames(): void
    {
        if (!(new GdCapabilities())->inventory()['image/gif']['decode']) {
            self::markTestSkipped('GIF decoding unavailable.');
        }
        // Two 1x1 frames (black and white); no generated fixture dependency.
        $header = "GIF89a".pack('vvCCC', 1, 1, 0x80, 0, 0)."\0\0\0\xFF\xFF\xFF";
        $frame = static fn (string $data): string => "\x21\xF9\x04\x00\x01\x00\x00\x00"
            ."\x2C".pack('vvvvC', 0, 0, 1, 1, 0)."\x02\x02".$data."\x00";
        $gif = $header.$frame("\x44\x01").$frame("\x4C\x01")."\x3B";
        $decoded = imagecreatefromstring($gif);
        self::assertInstanceOf(\GdImage::class, $decoded);
        self::assertSame(['red'=>0,'green'=>0,'blue'=>0,'alpha'=>0], imagecolorsforindex($decoded, imagecolorat($decoded, 0, 0)));
        // A GD image is a single raster; it cannot represent both frames.
    }
}
