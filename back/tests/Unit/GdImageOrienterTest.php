<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\GdImageOrienter;
use SymSvel\Module\Documents\Image\ImageOrientation;

final class GdImageOrienterTest extends TestCase
{
    public static function mappings(): iterable
    {
        yield 'normal' => [1, [[1,2,3],[4,5,6]]];
        yield 'mirror-horizontal' => [2, [[3,2,1],[6,5,4]]];
        yield 'rotate-180' => [3, [[6,5,4],[3,2,1]]];
        yield 'mirror-vertical' => [4, [[4,5,6],[1,2,3]]];
        yield 'transpose' => [5, [[1,4],[2,5],[3,6]]];
        yield 'rotate-clockwise' => [6, [[4,1],[5,2],[6,3]]];
        yield 'transverse' => [7, [[6,3],[5,2],[4,1]]];
        yield 'rotate-counterclockwise' => [8, [[3,6],[2,5],[1,4]]];
    }

    #[DataProvider('mappings')]
    public function testAllEightOrientationsPreserveExactRgbaPixels(int $value, array $expected): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('GD unavailable.');
        }
        $source = imagecreatetruecolor(3, 2);
        imagealphablending($source, false);
        imagesavealpha($source, true);
        $colors = [];
        for ($i = 1; $i <= 6; ++$i) {
            $color = imagecolorallocatealpha($source, $i * 20, $i * 30, $i * 10, $i * 15);
            self::assertNotFalse($color);
            $colors[$i] = imagecolorsforindex($source, $color);
            imagesetpixel($source, ($i - 1) % 3, intdiv($i - 1, 3), $color);
        }
        $image = (new GdImageOrienter())->apply($source, ImageOrientation::from($value));
        self::assertSame(count($expected[0]), imagesx($image));
        self::assertSame(count($expected), imagesy($image));
        foreach ($expected as $y => $row) {
            foreach ($row as $x => $id) {
                self::assertSame($colors[$id], imagecolorsforindex($image, imagecolorat($image, $x, $y)));
            }
        }
    }

    public function testPaletteTransparencySurvivesTruecolorConversion(): void
    {
        if (!function_exists('imagecreate')) {
            self::markTestSkipped('GD unavailable.');
        }
        $source = imagecreate(2, 1);
        $transparent = imagecolorallocate($source, 255, 0, 0);
        $opaque = imagecolorallocate($source, 0, 255, 0);
        imagecolortransparent($source, $transparent);
        imagesetpixel($source, 0, 0, $transparent);
        imagesetpixel($source, 1, 0, $opaque);
        $result = (new GdImageOrienter())->apply($source, ImageOrientation::Rotate90Clockwise);
        self::assertTrue(imageistruecolor($result));
        self::assertSame(1, imagesx($result));
        self::assertSame(2, imagesy($result));
        self::assertSame(127, imagecolorsforindex($result, imagecolorat($result, 0, 0))['alpha']);
        self::assertSame(0, imagecolorsforindex($result, imagecolorat($result, 0, 1))['alpha']);
        self::assertSame(255, imagecolorsforindex($result, imagecolorat($result, 0, 1))['green']);
    }
}
