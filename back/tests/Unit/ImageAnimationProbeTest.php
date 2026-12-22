<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\ImageAnimation;
use SymSvel\Module\Documents\Image\ImageAnimationProbe;
use SymSvel\Module\Documents\Image\ImageContainerCursor;
use SymSvel\Module\Documents\Image\ImageOrientation;
use SymSvel\Module\Documents\Image\ImageOrientationProbe;
use SymSvel\Module\Documents\Upload\PreparedUpload;
use SymSvel\Module\Documents\Tests\Fixtures\PngCaptureFixture;

final class ImageAnimationProbeTest extends TestCase
{
    private const AVIF = 'AAAAIGZ0eXBhdmlmAAAAAGF2aWZtaWYxbWlhZk1BMUIAAADrbWV0YQAAAAAAAAAhaGRscgAAAAAAAAAAcGljdAAAAAAAAAAAAAAAAAAAAAAOcGl0bQAAAAAAAQAAAB5pbG9jAAAAAEQAAAEAAQAAAAEAAAETAAAAKQAAAChpaW5mAAAAAAABAAAAGmluZmUCAAAAAAEAAGF2MDFDb2xvcgAAAABqaXBycAAAAEtpcGNvAAAAFGlzcGUAAAAAAAAAAwAAAAIAAAAQcGl4aQAAAAADCAgIAAAADGF2MUOBAAwAAAAAE2NvbHJuY2x4AAEADQAGgAAAABdpcG1hAAAAAAAAAAEAAQQBAoMEAAAAMW1kYXQSAAoIGAQrRAQ0GhAyGxTHh4ZlAgggnlAAAABIWtlc1jEC4wsmZykQWA==';
    private const JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAACAAMDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDn6KKK80/Tj//Z';
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAMAAAACCAIAAAASFvFNAAAAEElEQVR4nGP8zwAFTDAGAwATKQED8NgHhAAAAABJRU5ErkJggg==';
    private const APNG = 'iVBORw0KGgoAAAANSUhEUgAAAAMAAAACCAIAAAASFvFNAAAACGFjVEwAAAACAAAAAPONk3AAAAAaZmNUTAAAAAAAAAADAAAAAgAAAAAAAAAAAAEACgAAP7ZcWAAAABBJREFUeJxj/M8ABUwwBgMAEykBA/DYB4QAAAAaZmNUTAAAAAEAAAADAAAAAgAAAAAAAAAAAAEACgAApMW2jAAAABlmZEFUAAAAAnicY2Rg+M/AwMDAwMDEAAMAESsBAymBG8YAAAAASUVORK5CYII=';
    private const GIF = 'R0lGODdhAwACAIEAAP8AAAAAAAAAAAAAACwAAAAAAwACAAAIBgABCBwYEAA7';
    private const ANIMATED_GIF = 'R0lGODlhAwACAIEAAP8AAAAAAAAAAAAAACH/C05FVFNDQVBFMi4wAwEAAAAh+QQACgAAACwAAAAAAwACAAAIBgABCBwYEAAh+QQBCgABACwAAAAAAwACAIEAAP8AAAAAAAAAAAAIBgABCBwYEAA7';
    private const WEBP = 'UklGRjwAAABXRUJQVlA4IDAAAADQAQCdASoDAAIAAUAmJaACdLoB+AADsAD+8ut//NgVzXPv9//S4P0uD9Lg/9KQAAA=';
    private const ANIMATED_WEBP = 'UklGRsQAAABXRUJQVlA4WAoAAAACAAAAAgAAAQAAQU5JTQYAAAAAAAAAAABBTk1GSgAAAAAAAAAAAAIAAAEAAGQAAAJWUDggMgAAADABAJ0BKgMAAgABQCYloAADcAD+8ut///mwP/bz/wR6Af//0uD//pcH//S4P/SkAAAAQU5NRkYAAAAAAAAAAAACAAABAABkAAAAVlA4IC4AAAA0AQCdASoDAAIAAAAmJaAAA3AA/vtV4///S4P/+lwf/9Lg/9Lg//rV5Vesq6AA';

    public static function images(): iterable
    {
        yield 'avif' => [self::AVIF, 'image/avif', ImageAnimation::Still];
        yield 'jpeg' => [self::JPEG, 'image/jpeg', ImageAnimation::Still];
        yield 'png' => [self::PNG, 'image/png', ImageAnimation::Still];
        yield 'apng' => [self::APNG, 'image/png', ImageAnimation::Animated];
        yield 'gif' => [self::GIF, 'image/gif', ImageAnimation::Still];
        yield 'animated-gif' => [self::ANIMATED_GIF, 'image/gif', ImageAnimation::Animated];
        yield 'webp' => [self::WEBP, 'image/webp', ImageAnimation::Still];
        yield 'animated-webp' => [self::ANIMATED_WEBP, 'image/webp', ImageAnimation::Animated];
    }

    #[DataProvider('images')]
    public function testRealStillAndAnimatedFixtures(string $encoded, string $mime, ImageAnimation $expected): void
    {
        $this->assertProbe(base64_decode($encoded, true), $mime, $expected);
    }

    public function testTruncatedMalformedAndTrailingContainersDoNotQualifyAsStill(): void
    {
        foreach ([[self::AVIF, 'image/avif'], [self::JPEG, 'image/jpeg'], [self::PNG, 'image/png'], [self::GIF, 'image/gif'], [self::WEBP, 'image/webp']] as [$encoded, $mime]) {
            $bytes = base64_decode($encoded, true);
            $this->assertProbe(substr($bytes, 0, -1), $mime, ImageAnimation::Indeterminate);
            $this->assertProbe($bytes.'tail', $mime, ImageAnimation::Indeterminate);
            $this->assertProbe('not an image', $mime, ImageAnimation::Indeterminate);
        }
        $this->assertProbe(base64_decode(self::PNG, true), 'image/webp', ImageAnimation::Indeterminate);
    }

    public function testAnimationMarkerInsideOpaquePayloadIsNotAnAnimationChunk(): void
    {
        $png = base64_decode(self::PNG, true);
        $comment = "note\0acTL fcTL fdAT";
        $chunk = pack('N', strlen($comment)).'tEXt'.$comment.hash('crc32b', 'tEXt'.$comment, true);
        $this->assertProbe(substr($png, 0, 33).$chunk.substr($png, 33), 'image/png', ImageAnimation::Still);
        $gif = base64_decode(self::GIF, true);
        $comment = "\x21\xFE\x03\x2C\x21\x3B\0";
        $this->assertProbe(substr($gif, 0, -1).$comment."\x3B", 'image/gif', ImageAnimation::Still);
    }

    public function testLargePngPayloadIsSkippedAndLateAnimationEvidenceIsNotMissed(): void
    {
        $png = base64_decode(self::PNG, true);
        $payload = str_repeat('x', 2 * 1024 * 1024);
        $chunk = static fn (string $type, string $data): string =>
            pack('N', strlen($data)).$type.$data.hash('crc32b', $type.$data, true);
        $this->assertProbe(substr($png, 0, 33).$chunk('tEXt', "note\0".$payload).substr($png, 33),
            'image/png', ImageAnimation::Still);
        // Even a late, invalid animation chunk must never qualify as still.
        $this->assertProbe(substr($png, 0, -12).$chunk('tEXt', "note\0".$payload).$chunk('acTL', pack('NN', 2, 0)).substr($png, -12),
            'image/png', ImageAnimation::Animated);
    }

    public function testWorkBudgetAndUnqualifiedContainersFailClosed(): void
    {
        $png = base64_decode(self::PNG, true);
        $chunk = pack('N', 0).'tEXt'.hash('crc32b', 'tEXt', true);
        $this->assertProbe(substr($png, 0, 33).str_repeat($chunk, ImageContainerCursor::MAX_OPERATIONS).substr($png, 33),
            'image/png', ImageAnimation::Indeterminate);
        foreach (['image/svg+xml'] as $mime) {
            $this->assertProbe('unqualified', $mime, ImageAnimation::Indeterminate);
        }
    }

    public function testUnsupportedMimeRewindsAnAlreadyReadStreamWithoutChangingBytes(): void
    {
        foreach (['image/svg+xml'] as $mime) {
            $bytes = 'unqualified';
            $stream = tmpfile();
            fwrite($stream, $bytes);
            fflush($stream);
            $upload = new PreparedUpload($stream, 'fixture', $mime, 'bin', strlen($bytes), hash('sha256', $bytes));
            try {
                self::assertSame(0, fseek($stream, 4));
                self::assertSame(4, ftell($stream));
                self::assertSame(ImageAnimation::Indeterminate, (new ImageAnimationProbe())->inspect($upload));
                self::assertSame(0, ftell($stream));
                self::assertSame($bytes, stream_get_contents($stream));
                self::assertSame(ImageAnimation::Indeterminate, (new ImageAnimationProbe())->inspect($upload));
                self::assertSame(0, ftell($stream));
            } finally {
                $upload->close();
            }
        }
    }

    public function testJpegMultiframeAndAmbiguousMetadataFailClosed(): void
    {
        $jpeg = base64_decode(self::JPEG, true);
        $segment = static fn (int $marker, string $payload): string =>
            "\xFF".chr($marker).pack('n', strlen($payload) + 2).$payload;
        $this->assertProbe($jpeg.$jpeg, 'image/jpeg', ImageAnimation::Indeterminate);
        $this->assertProbe(substr($jpeg, 0, 2).$segment(0xE2, "MPF\0".str_repeat("\0", 16)).substr($jpeg, 2),
            'image/jpeg', ImageAnimation::Indeterminate);
        $this->assertProbe(substr($jpeg, 0, 2).$segment(0xE2, "ICC_PROFILE\0\x01\x01".'opaque').substr($jpeg, 2),
            'image/jpeg', ImageAnimation::Still);
        $this->assertProbe(substr($jpeg, 0, -2).$segment(0xE1, "Exif\0\0")."\xFF\xD9",
            'image/jpeg', ImageAnimation::Indeterminate);
        $this->assertProbe(substr($jpeg, 0, 2).$segment(0xFE, "embedded \xFF\xD9\xFF\xD8 MPF\0").substr($jpeg, 2),
            'image/jpeg', ImageAnimation::Still);
    }

    public function testJpegEntropyScanCrossesBlockBoundaryAndIgnoresStuffing(): void
    {
        // Structural fixture, not a claim that the inserted entropy decodes.
        $jpeg = base64_decode(self::JPEG, true);
        $prefix = substr($jpeg, 0, -2);
        $this->assertProbe($prefix.str_repeat("\x7F", 8191)."\xFF\x00\xFF\xD0".str_repeat("\x7F", 16384)."\xFF\xD9",
            'image/jpeg', ImageAnimation::Still);
        $this->assertProbe($prefix.str_repeat("\x7F", 8192)."\xFF",
            'image/jpeg', ImageAnimation::Indeterminate);
    }

    public function testRealProgressiveJpegWithMultipleScansIsStill(): void
    {
        if (!function_exists('imagejpeg')) {
            self::markTestSkipped('GD JPEG unavailable.');
        }
        $image = imagecreatetruecolor(64, 48);
        imageinterlace($image, true);
        ob_start();
        try {
            self::assertTrue(imagejpeg($image));
            $jpeg = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertIsString($jpeg);
        self::assertStringContainsString("\xFF\xC2", $jpeg);
        $this->assertProbe($jpeg, 'image/jpeg', ImageAnimation::Still);
    }

    public function testAvifSequenceDeclarationsAndAmbiguousTracksNeverQualifyAsStill(): void
    {
        $avif = base64_decode(self::AVIF, true);
        $box = static fn (string $type, string $payload): string =>
            pack('N', strlen($payload) + 8).$type.$payload;
        $firstBoxSize = unpack('N', $avif)[1];
        $tail = substr($avif, $firstBoxSize);
        // Synthetic declarations, not complete encoded animation fixtures.
        $this->assertProbe($box('ftyp', 'avis'.pack('N', 0).'avisavif').$tail,
            'image/avif', ImageAnimation::Animated);
        $this->assertProbe($box('ftyp', 'avif'.pack('N', 0).'avifavis').$tail,
            'image/avif', ImageAnimation::Animated);
        $this->assertProbe($avif.$box('moov', ''), 'image/avif', ImageAnimation::Indeterminate);
        $this->assertProbe($avif.$box('moof', ''), 'image/avif', ImageAnimation::Indeterminate);
        $this->assertProbe($box('ftyp', 'mif1'.pack('N', 0).'avif').$tail,
            'image/avif', ImageAnimation::Indeterminate);
        // A matching byte string in an opaque payload is not a brand or track.
        $this->assertProbe($avif.$box('free', 'avis moov moof'), 'image/avif', ImageAnimation::Still);
    }

    public function testAvifBoxFramingAndRequiredMetadataFailClosed(): void
    {
        $avif = base64_decode(self::AVIF, true);
        $box = static fn (string $type, string $payload): string =>
            pack('N', strlen($payload) + 8).$type.$payload;
        $firstBoxSize = unpack('N', $avif)[1];
        $ftyp = substr($avif, 0, $firstBoxSize);
        $metaSize = unpack('N', $avif, $firstBoxSize)[1];
        $meta = substr($avif, $firstBoxSize, $metaSize);
        $data = substr($avif, $firstBoxSize + $metaSize);
        $this->assertProbe($ftyp.$meta.$meta.$data, 'image/avif', ImageAnimation::Indeterminate);
        $this->assertProbe($ftyp.$data, 'image/avif', ImageAnimation::Indeterminate);
        $this->assertProbe($ftyp.$meta, 'image/avif', ImageAnimation::Indeterminate);
        $this->assertProbe($ftyp.$box('meta', "\0\0\0\0".$box('hdlr', str_repeat("\0", 24))).$data,
            'image/avif', ImageAnimation::Indeterminate);
        // The child's declared extent crosses the meta boundary, even
        // though more physical bytes follow in the outer file.
        $this->assertProbe($ftyp.$box('meta', "\0\0\0\0".pack('N', 32).'hdlr').$data,
            'image/avif', ImageAnimation::Indeterminate);
        foreach ([0, 1, 7, 0xFFFFFFFF] as $size) {
            $this->assertProbe($avif.pack('N', $size).'free', 'image/avif', ImageAnimation::Indeterminate);
        }
        $this->assertProbe($avif.str_repeat($box('free', ''), ImageContainerCursor::MAX_OPERATIONS),
            'image/avif', ImageAnimation::Indeterminate);
    }

    public function testRealGdAvifWithAlphaIsNotMistakenForAnimation(): void
    {
        if (!function_exists('imageavif') || !function_exists('imagecreatefromavif')
            || !(gd_info()['AVIF Support'] ?? false)) {
            self::markTestSkipped('GD AVIF unavailable.');
        }
        $image = imagecreatetruecolor(32, 24);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 100, 150, 200, 80));
        ob_start();
        try {
            self::assertTrue(imageavif($image));
            $avif = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertIsString($avif);
        self::assertNotSame('', $avif);
        $decoded = imagecreatefromstring($avif);
        self::assertInstanceOf(\GdImage::class, $decoded);
        self::assertGreaterThan(0, (imagecolorat($decoded, 0, 0) >> 24) & 0x7F);
        $this->assertProbe($avif, 'image/avif', ImageAnimation::Still);
        $this->assertOrientation($avif, 'image/avif', ImageOrientation::Normal);
    }

    public function testAmbiguousGifApplicationExtensionCannotCertifyStill(): void
    {
        $gif = base64_decode(self::GIF, true);
        $extension = "\x21\xFF\x0BNETSCAPE2.0\x03\x01\0\0\0";
        $this->assertProbe(substr($gif, 0, -1).$extension."\x3B", 'image/gif', ImageAnimation::Indeterminate);
    }

    public function testOrientationAdmissionIsSeparateFromStillClassification(): void
    {
        $png = base64_decode(self::PNG, true);
        $gif = base64_decode(self::GIF, true);
        $webp = base64_decode(self::WEBP, true);
        foreach ([[$png,'image/png'],[$gif,'image/gif'],[$webp,'image/webp']] as [$bytes,$mime]) {
            $this->assertOrientation($bytes, $mime, ImageOrientation::Normal);
        }
        $chunk = static fn (string $type, string $payload): string =>
            pack('N', strlen($payload)).$type.$payload.hash('crc32b', $type.$payload, true);
        foreach (['eXIf','iTXt','tEXt','zTXt','vpAg'] as $type) {
            $bytes = substr($png, 0, 33).$chunk($type, 'opaque metadata').substr($png, 33);
            $this->assertProbe($bytes, 'image/png', ImageAnimation::Still);
            $this->assertOrientation($bytes, 'image/png', null);
        }

        $riffChunk = static fn (string $type, string $payload): string =>
            $type.pack('V', strlen($payload)).$payload.(strlen($payload) % 2 === 0 ? '' : "\0");
        foreach ([['EXIF', 0x08], ['XMP ', 0x04]] as [$type,$flag]) {
            $extended = $riffChunk('VP8X', chr($flag)."\0\0\0\x02\0\0\x01\0\0");
            $body = 'WEBP'.$extended.substr($webp, 12).$riffChunk($type, 'opaque');
            $bytes = 'RIFF'.pack('V', strlen($body)).$body;
            $this->assertProbe($bytes, 'image/webp', ImageAnimation::Still);
            $this->assertOrientation($bytes, 'image/webp', null);
        }
        $this->assertOrientation(base64_decode(self::AVIF, true), 'image/avif', ImageOrientation::Normal);
    }

    public function testBoundedPngCaptureMetadataIsOrientationNeutral(): void
    {
        $png = base64_decode(self::PNG, true);
        $exif = PngCaptureFixture::exif(3, 2, 'Synthetic capture');
        $xmp = PngCaptureFixture::xmp(3, 2, 'Synthetic capture');
        $chunk = PngCaptureFixture::chunk(...);
        $insert = static fn (string $metadata): string => substr($png, 0, 33).$metadata.substr($png, 33);
        $e = $chunk('eXIf', $exif);
        $x = $chunk('iTXt', $xmp);
        foreach ([$e, $x, $e.$x] as $metadata) {
            $this->assertOrientation($insert($metadata), 'image/png', ImageOrientation::Normal);
        }
        foreach ([
            $e.$e, $x.$x, $chunk('eXIf', $exif."\0"),
            $chunk('eXIf', substr_replace($exif, pack('N', 0xffffffff), 18, 4)),
            $chunk('eXIf', substr_replace($exif, pack('n', 0x0112), 10, 2)),
            $chunk('eXIf', PngCaptureFixture::exif(2, 3, 'Synthetic capture')),
            $chunk('iTXt', PngCaptureFixture::xmp(2, 3, 'Synthetic capture')),
            $chunk('iTXt', str_replace('rdf:about=""', 'rdf:about="" exif:Orientation="6"', $xmp)),
            $chunk('iTXt', str_replace('</rdf:Description>', '<exif:Orientation>6</exif:Orientation></rdf:Description>', $xmp)),
            $chunk('iTXt', str_replace('Synthetic capture', '&unknown;', $xmp)),
            $chunk('iTXt', substr_replace($xmp, "\x01", strlen('XML:com.adobe.xmp') + 1, 1)),
            $chunk('iTXt', $xmp.str_repeat(' ', 4096)),
            substr($e, 0, -4)."\0\0\0\0",
        ] as $metadata) {
            $this->assertOrientation($insert($metadata), 'image/png', null);
        }
        $this->assertOrientation(substr($png, 0, -12).$e.substr($png, -12), 'image/png', null);
        $apng = base64_decode(self::APNG, true);
        $this->assertProbe(substr($apng, 0, 33).$e.$x.substr($apng, 33), 'image/png', ImageAnimation::Animated);
    }

    public function testAvifTransformPropertiesAndAmbiguousAssociationsFailClosed(): void
    {
        $avif = base64_decode(self::AVIF, true);
        $box = static fn (string $type, string $payload): string => pack('N', strlen($payload)+8).$type.$payload;
        // Structural mutations only: the offsets to AV1 data are intentionally
        // not repaired, because this test does not claim decodability.
        foreach (['irot'=>"\x01", 'imir'=>"\0", 'clap'=>str_repeat("\0",32), 'zzzz'=>'opaque'] as $type=>$payload) {
            $modified = self::appendAvifProperty($avif, $box($type,$payload));
            $this->assertProbe($modified, 'image/avif', ImageAnimation::Still);
            $this->assertOrientation($modified, 'image/avif', null);
        }
        $this->assertOrientation(self::appendAvifProperty($avif, $box('pasp', pack('NN',2,1))), 'image/avif', null);
        $this->assertOrientation(self::appendAvifProperty($avif, $box('pasp', pack('NN',1,1))), 'image/avif', ImageOrientation::Normal);
        $this->assertOrientation(str_replace('av01Color', 'ExifColor', $avif), 'image/avif', null);
        // Existing fixture has one ipma entry, four associations.
        $offset = strpos($avif, 'ipma');
        self::assertNotFalse($offset);
        $length = unpack('N', $avif, $offset-4)[1];
        $bad = substr_replace($avif, "\xFF", $offset-4+$length-1, 1);
        $this->assertProbe($bad, 'image/avif', ImageAnimation::Still);
        $this->assertOrientation($bad, 'image/avif', null);
    }

    private static function appendAvifProperty(string $avif, string $property): string
    {
        $offsets = [];
        foreach (['meta','iprp','ipco'] as $name) {
            $offset = strpos($avif, $name);
            self::assertNotFalse($offset);
            $offsets[] = $offset-4;
        }
        $ipco = $offsets[2];
        $end = $ipco + unpack('N', $avif, $ipco)[1];
        foreach ($offsets as $offset) {
            $size = unpack('N', $avif, $offset)[1];
            $avif = substr_replace($avif, pack('N', $size+strlen($property)), $offset, 4);
        }
        return substr_replace($avif, $property, $end, 0);
    }

    public function testStillGateRejectsAnimationAndUncertainty(): void
    {
        ImageAnimation::Still->assertStill();
        foreach ([ImageAnimation::Animated, ImageAnimation::Indeterminate] as $status) {
            try {
                $status->assertStill();
                self::fail('Expected still-generation rejection');
            } catch (\DomainException $error) {
                self::assertSame($status === ImageAnimation::Animated
                    ? 'documents.upload.image_animation' : 'documents.upload.image_animation_indeterminate', $error->getMessage());
            }
        }
    }

    private function assertOrientation(string $bytes, string $mime, ?ImageOrientation $expected): void
    {
        $stream = tmpfile();
        fwrite($stream, $bytes);
        fflush($stream);
        $upload = new PreparedUpload($stream, 'fixture', $mime, 'bin', strlen($bytes), hash('sha256', $bytes));
        try {
            if ($expected === null) {
                try {
                    (new ImageOrientationProbe())->inspect($upload);
                    self::fail('Expected orientation rejection');
                } catch (\InvalidArgumentException $exception) {
                    self::assertSame('documents.upload.invalid_image_orientation', $exception->getMessage());
                }
            } else {
                self::assertSame($expected, (new ImageOrientationProbe())->inspect($upload));
            }
            self::assertSame(0, ftell($stream));
            self::assertSame($upload->sha256, hash('sha256', stream_get_contents($upload->stream())));
        } finally {
            $upload->close();
        }
    }

    private function assertProbe(string $bytes, string $mime, ImageAnimation $expected): void
    {
        $stream = tmpfile();
        fwrite($stream, $bytes);
        fflush($stream);
        $upload = new PreparedUpload($stream, 'fixture', $mime, 'bin', strlen($bytes), hash('sha256', $bytes));
        try {
            self::assertSame($expected, (new ImageAnimationProbe())->inspect($upload));
            self::assertSame(0, ftell($stream));
            self::assertSame($upload->sha256, hash('sha256', stream_get_contents($upload->stream())));
        } finally {
            $upload->close();
        }
    }
}
