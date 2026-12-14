<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\ImageAnimation;
use SymSvel\Module\Documents\Image\ImageAnimationProbe;
use SymSvel\Module\Documents\Image\ImageContainerCursor;
use SymSvel\Module\Documents\Upload\PreparedUpload;

final class ImageAnimationProbeTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAMAAAACCAIAAAASFvFNAAAAEElEQVR4nGP8zwAFTDAGAwATKQED8NgHhAAAAABJRU5ErkJggg==';
    private const APNG = 'iVBORw0KGgoAAAANSUhEUgAAAAMAAAACCAIAAAASFvFNAAAACGFjVEwAAAACAAAAAPONk3AAAAAaZmNUTAAAAAAAAAADAAAAAgAAAAAAAAAAAAEACgAAP7ZcWAAAABBJREFUeJxj/M8ABUwwBgMAEykBA/DYB4QAAAAaZmNUTAAAAAEAAAADAAAAAgAAAAAAAAAAAAEACgAApMW2jAAAABlmZEFUAAAAAnicY2Rg+M/AwMDAwMDEAAMAESsBAymBG8YAAAAASUVORK5CYII=';
    private const GIF = 'R0lGODdhAwACAIEAAP8AAAAAAAAAAAAAACwAAAAAAwACAAAIBgABCBwYEAA7';
    private const ANIMATED_GIF = 'R0lGODlhAwACAIEAAP8AAAAAAAAAAAAAACH/C05FVFNDQVBFMi4wAwEAAAAh+QQACgAAACwAAAAAAwACAAAIBgABCBwYEAAh+QQBCgABACwAAAAAAwACAIEAAP8AAAAAAAAAAAAIBgABCBwYEAA7';
    private const WEBP = 'UklGRjwAAABXRUJQVlA4IDAAAADQAQCdASoDAAIAAUAmJaACdLoB+AADsAD+8ut//NgVzXPv9//S4P0uD9Lg/9KQAAA=';
    private const ANIMATED_WEBP = 'UklGRsQAAABXRUJQVlA4WAoAAAACAAAAAgAAAQAAQU5JTQYAAAAAAAAAAABBTk1GSgAAAAAAAAAAAAIAAAEAAGQAAAJWUDggMgAAADABAJ0BKgMAAgABQCYloAADcAD+8ut///mwP/bz/wR6Af//0uD//pcH//S4P/SkAAAAQU5NRkYAAAAAAAAAAAACAAABAABkAAAAVlA4IC4AAAA0AQCdASoDAAIAAAAmJaAAA3AA/vtV4///S4P/+lwf/9Lg/9Lg//rV5Vesq6AA';

    public static function images(): iterable
    {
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
        foreach ([[self::PNG, 'image/png'], [self::GIF, 'image/gif'], [self::WEBP, 'image/webp']] as [$encoded, $mime]) {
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
        foreach (['image/jpeg','image/avif','image/svg+xml'] as $mime) {
            $this->assertProbe('unqualified', $mime, ImageAnimation::Indeterminate);
        }
    }

    public function testUnsupportedMimeRewindsAnAlreadyReadStreamWithoutChangingBytes(): void
    {
        foreach (['image/jpeg', 'image/avif', 'image/svg+xml'] as $mime) {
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

    public function testAmbiguousGifApplicationExtensionCannotCertifyStill(): void
    {
        $gif = base64_decode(self::GIF, true);
        $extension = "\x21\xFF\x0BNETSCAPE2.0\x03\x01\0\0\0";
        $this->assertProbe(substr($gif, 0, -1).$extension."\x3B", 'image/gif', ImageAnimation::Indeterminate);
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
