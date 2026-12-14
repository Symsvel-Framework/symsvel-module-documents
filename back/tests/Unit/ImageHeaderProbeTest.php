<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\ImageHeaderProbe;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Upload\PreparedUpload;
use SymSvel\Module\Documents\Upload\UploadPreparer;
use SymSvel\Module\Documents\UploadPolicy;

final class ImageHeaderProbeTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAMAAAACCAIAAAASFvFNAAAAFUlEQVR4nGO8o2HDwMDAwMDAxAADABdcAUT69QRgAAAAAElFTkSuQmCC';
    private const GIF = 'R0lGODdhAwACAIEAANwoPAAAAAAAAAAAACwAAAAAAwACAAAIBgABCBwYEAA7';
    private const WEBP = 'UklGRjoAAABXRUJQVlA4IC4AAACQAQCdASoDAAIAAUAmJaACdLoAA5gA/u7/n+N2WcOD3/30A/70A/70A/r4AAAA';
    private const AVIF = 'AAAAIGZ0eXBhdmlmAAAAAGF2aWZtaWYxbWlhZk1BMUIAAADrbWV0YQAAAAAAAAAhaGRscgAAAAAAAAAAcGljdAAAAAAAAAAAAAAAAAAAAAAOcGl0bQAAAAAAAQAAAB5pbG9jAAAAAEQAAAEAAQAAAAEAAAETAAAAKQAAAChpaW5mAAAAAAABAAAAGmluZmUCAAAAAAEAAGF2MDFDb2xvcgAAAABqaXBycAAAAEtpcGNvAAAAFGlzcGUAAAAAAAAAAwAAAAIAAAAQcGl4aQAAAAADCAgIAAAADGF2MUOBAAwAAAAAE2NvbHJuY2x4AAEADQAGgAAAABdpcG1hAAAAAAAAAAEAAQQBAoMEAAAAMW1kYXQSAAoIGAQrRAQ0GhAyGxTHh4ZlAgggnlAAAABIWtlc1jEC4wsmZykQWA==';
    private const JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAACAAMDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDn6KKK80/Tj//Z';

    public static function images(): iterable
    {
        yield 'png' => [self::PNG, 'image/png', 'png'];
        yield 'gif' => [self::GIF, 'image/gif', 'gif'];
        yield 'webp' => [self::WEBP, 'image/webp', 'webp'];
        yield 'avif' => [self::AVIF, 'image/avif', 'avif'];
        yield 'jpeg' => [self::JPEG, 'image/jpeg', 'jpg'];
    }

    #[DataProvider('images')]
    public function testReadsRawDimensionsFromRealStagedBytes(string $encoded, string $mime, string $extension): void
    {
        $bytes = base64_decode($encoded, true);
        $source = fopen('php://temp', 'w+b');
        fwrite($source, $bytes);
        rewind($source);
        try {
            $upload = (new UploadPreparer())->prepareStream($source, 'untrusted-name.txt', new UploadPolicy(4096, [$mime => $extension]));
            try {
                $header = (new ImageHeaderProbe())->inspect($upload, new ImagePolicy(), 6);
                self::assertSame($mime, $header->mimeType);
                self::assertSame(3, $header->rawWidth);
                self::assertSame(2, $header->rawHeight);
                self::assertSame(0, ftell($upload->stream()));
                self::assertSame($bytes, stream_get_contents($upload->stream()));
                self::assertSame(hash('sha256', $bytes), $upload->sha256);
            } finally {
                $upload->close();
            }
        } finally {
            fclose($source);
        }
    }

    public function testRejectsPixelBudgetAndBothWeightLimits(): void
    {
        $upload = self::fixture(base64_decode(self::PNG, true));
        $probe = new ImageHeaderProbe();
        try {
            foreach ([
                [new ImagePolicy(), 5, null, 'documents.upload.image_pixels'],
                [new ImagePolicy(maxBytes: 1), 6, null, 'documents.upload.too_large'],
                [new ImagePolicy(), 6, 1, 'documents.upload.too_large'],
                [new ImagePolicy(maxWidth: 2, maxHeight: 2), 6, null, 'documents.upload.image_dimensions'],
            ] as [$policy, $pixels, $business, $key]) {
                try {
                    $probe->inspect($upload, $policy, $pixels, $business);
                    self::fail('Expected hard rejection');
                } catch (\InvalidArgumentException $error) {
                    self::assertSame($key, $error->getMessage());
                }
            }
        } finally {
            $upload->close();
        }
    }

    public function testUnorientedHeaderCanOnlyPassIfOneOrientationFits(): void
    {
        $upload = self::fixture(base64_decode(self::PNG, true));
        try {
            $header = (new ImageHeaderProbe())->inspect($upload, new ImagePolicy(maxWidth: 2, maxHeight: 3), 6);
            self::assertSame(3, $header->rawWidth);
            self::assertSame(2, $header->rawHeight);
        } finally {
            $upload->close();
        }
    }

    public function testRejectsUnknownMismatchAndUnrecognizableHeader(): void
    {
        foreach ([
            ['not an image', 'image/png', 'documents.upload.invalid_image'],
            [base64_decode(self::PNG, true), 'image/jpeg', 'documents.upload.invalid_image'],
            [base64_decode(self::PNG, true), 'image/svg+xml', 'documents.upload.disallowed_type'],
        ] as [$bytes, $mime, $key]) {
            $upload = self::fixture($bytes, $mime);
            try {
                try {
                    (new ImageHeaderProbe())->inspect($upload, new ImagePolicy(), 100);
                    self::fail('Expected hard rejection');
                } catch (\InvalidArgumentException $error) {
                    self::assertSame($key, $error->getMessage());
                }
                self::assertSame($bytes, stream_get_contents($upload->stream()));
            } finally {
                $upload->close();
            }
        }
    }

    public function testHeaderSuccessDoesNotClaimCompleteImageValidity(): void
    {
        // A PNG without its image data: the native header reader still sees
        // dimensions. This result MUST NOT authorize import or generation.
        $bytes = substr(base64_decode(self::PNG, true), 0, 33);
        $upload = self::fixture($bytes);
        try {
            $header = (new ImageHeaderProbe())->inspect($upload, new ImagePolicy(), 6);
            self::assertSame(3, $header->rawWidth);
        } finally {
            $upload->close();
        }
    }

    public function testRejectsAbsurdContainerDimensionsBeforeDecode(): void
    {
        $bytes = base64_decode(self::PNG, true);
        $ihdr = pack('NN', 100000, 100000).substr($bytes, 24, 5);
        $bytes = substr($bytes, 0, 16).$ihdr.hash('crc32b', 'IHDR'.$ihdr, true).substr($bytes, 33);
        $upload = self::fixture($bytes);
        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('documents.upload.image_dimensions');
            (new ImageHeaderProbe())->inspect($upload, new ImagePolicy(), 36_000_000);
        } finally {
            $upload->close();
        }
    }

    public function testRejectsHeaderOutsideBoundedPrefix(): void
    {
        $jpeg = base64_decode(self::JPEG, true);
        $segment = "\xFF\xE2".pack('n', 65535).str_repeat("\0", 65533);
        $bytes = substr($jpeg, 0, 2).str_repeat($segment, 17).substr($jpeg, 2);
        $upload = self::fixture($bytes, 'image/jpeg');
        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('documents.upload.invalid_image');
            (new ImageHeaderProbe())->inspect($upload, new ImagePolicy(), 6);
        } finally {
            $upload->close();
        }
    }

    private static function fixture(string $bytes, string $mime = 'image/png'): PreparedUpload
    {
        $stream = tmpfile();
        fwrite($stream, $bytes);
        fflush($stream);
        return new PreparedUpload($stream, 'fixture', $mime, 'bin', strlen($bytes), hash('sha256', $bytes));
    }
}
