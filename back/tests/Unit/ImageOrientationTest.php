<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\ImageHeader;
use SymSvel\Module\Documents\Image\ImageOrientation;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\JpegOrientationProbe;
use SymSvel\Module\Documents\Upload\PreparedUpload;

final class ImageOrientationTest extends TestCase
{
    public static function orientations(): iterable
    {
        foreach (range(1, 8) as $orientation) {
            yield 'orientation-'.$orientation => [$orientation];
        }
    }

    #[DataProvider('orientations')]
    public function testNativeExifAndOrientedDimensions(int $value): void
    {
        $upload = self::fixture(self::jpeg(self::segment($value)));
        try {
            $orientation = (new JpegOrientationProbe())->inspect($upload);
            self::assertSame($value, $orientation->value);
            self::assertSame($value >= 5, $orientation->swapsAxes());
            self::assertSame($value >= 5 ? ['width'=>2,'height'=>3] : ['width'=>3,'height'=>2],
                $orientation->dimensions(new ImageHeader('image/jpeg', 3, 2), new ImagePolicy()));
            self::assertSame(0, ftell($upload->stream()));
            self::assertSame($upload->sha256, hash('sha256', stream_get_contents($upload->stream())));
        } finally {
            $upload->close();
        }
    }

    public function testMissingExifIsNormalOnlyWhenInitialScanIsReached(): void
    {
        $upload = self::fixture(self::jpeg());
        try {
            self::assertSame(ImageOrientation::Normal, (new JpegOrientationProbe())->inspect($upload));
        } finally {
            $upload->close();
        }
        $upload = self::fixture("\xFF\xD8");
        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('documents.upload.invalid_image_orientation');
            (new JpegOrientationProbe())->inspect($upload);
        } finally {
            $upload->close();
        }
    }

    public function testInvalidAndDuplicateExifAreRejected(): void
    {
        foreach ([self::segment(9), self::segment(6).self::segment(1)] as $segment) {
            $upload = self::fixture(self::jpeg($segment));
            try {
                try {
                    (new JpegOrientationProbe())->inspect($upload);
                    self::fail('Expected orientation rejection');
                } catch (\InvalidArgumentException $error) {
                    self::assertSame('documents.upload.invalid_image_orientation', $error->getMessage());
                }
            } finally {
                $upload->close();
            }
        }
    }

    public function testXmpAndUnknownApp1AreNotAssumedToBeNormal(): void
    {
        foreach ([
            "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta/>",
            "http://ns.adobe.com/xmp/extension/\0opaque",
            "unknown application data",
        ] as $payload) {
            $segment = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;
            foreach ([$segment, self::segment(6).$segment] as $metadata) {
                $upload = self::fixture(self::jpeg($metadata));
                try {
                    try {
                        (new JpegOrientationProbe())->inspect($upload);
                        self::fail('Expected unqualified APP1 rejection');
                    } catch (\InvalidArgumentException $exception) {
                        self::assertSame('documents.upload.invalid_image_orientation', $exception->getMessage());
                    }
                    self::assertSame($upload->sha256, hash('sha256', stream_get_contents($upload->stream())));
                } finally {
                    $upload->close();
                }
            }
        }
    }

    public function testOrientedAxesCannotBypassActualPolicy(): void
    {
        $header = new ImageHeader('image/jpeg', 3, 2);
        $policy = new ImagePolicy(maxWidth: 2, maxHeight: 3);
        self::assertSame(['width'=>2,'height'=>3], ImageOrientation::Rotate90Clockwise->dimensions($header, $policy));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('documents.upload.image_dimensions');
        ImageOrientation::Normal->dimensions($header, $policy);
    }

    private static function jpeg(string $segment = ''): string
    {
        if (!function_exists('exif_read_data') || !function_exists('imagejpeg')) {
            self::markTestSkipped('Native EXIF and GD JPEG are required for codec qualification.');
        }
        $image = imagecreatetruecolor(3, 2);
        ob_start();
        try {
            self::assertTrue(imagejpeg($image));
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        return substr($bytes, 0, 2).$segment.substr($bytes, 2);
    }

    private static function segment(int $orientation): string
    {
        // Minimal little-endian TIFF IFD0 containing a SHORT Orientation.
        $tiff = "II".pack('vV', 42, 8).pack('v', 1)
            .pack('vvVvv', 0x0112, 3, 1, $orientation, 0).pack('V', 0);
        $payload = "Exif\0\0".$tiff;
        return "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;
    }

    private static function fixture(string $bytes): PreparedUpload
    {
        $stream = tmpfile();
        fwrite($stream, $bytes);
        fflush($stream);
        return new PreparedUpload($stream, 'fixture.jpg', 'image/jpeg', 'jpg', strlen($bytes), hash('sha256', $bytes));
    }
}
