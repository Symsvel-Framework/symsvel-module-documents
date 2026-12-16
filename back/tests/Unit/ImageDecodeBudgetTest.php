<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Image\ImageDecodeBudget;
use SymSvel\Module\Documents\Image\ImageHeader;
use SymSvel\Module\Documents\Image\PhpMemoryHeadroom;

final class ImageDecodeBudgetTest extends TestCase
{
    public function testExactBudgetAndRotationIndependentPixelCount(): void
    {
        $bytes = 100;
        $expected = ImageDecodeBudget::FIXED_BYTES + 100 * 2 + 300 * 200 * 16;
        $budget = new ImageDecodeBudget(60_000, $expected);
        self::assertSame($expected, $budget->assertFits(new ImageHeader('image/jpeg', 300, 200), $bytes, null));
        self::assertSame($expected, $budget->assertFits(new ImageHeader('image/jpeg', 200, 300), $bytes, $expected));
    }

    public function testIndependentTechnicalAndPhpLimits(): void
    {
        $header = new ImageHeader('image/jpeg', 6000, 6000);
        $expected = ImageDecodeBudget::FIXED_BYTES + 2 * 1024 * 1024 + 36_000_000 * 16;
        self::assertSame($expected, (new ImageDecodeBudget(36_000_000, $expected))->assertFits($header, 1024 * 1024, null));
        foreach ([
            [new ImageDecodeBudget(36_000_000, $expected - 1), null],
            [new ImageDecodeBudget(36_000_000, $expected), $expected - 1],
            [new ImageDecodeBudget(36_000_000, PHP_INT_MAX), 0],
            [new ImageDecodeBudget(36_000_000, PHP_INT_MAX), 128 * 1024 * 1024],
        ] as [$budget, $headroom]) {
            $this->assertRejected($budget, $header, 1024 * 1024, $headroom, 'documents.upload.image_memory');
        }
    }

    public function testLimitsRejectBeforeOverflow(): void
    {
        $budget = new ImageDecodeBudget(PHP_INT_MAX, PHP_INT_MAX);
        $this->assertRejected($budget, new ImageHeader('image/png', PHP_INT_MAX, 2), 1, null, 'documents.upload.image_pixels');
        $this->assertRejected($budget, new ImageHeader('image/png', PHP_INT_MAX, 1), 1, null, 'documents.upload.image_memory');
        $this->assertRejected($budget, new ImageHeader('image/png', 1, 1), PHP_INT_MAX, null, 'documents.upload.image_memory');
        $this->assertRejected($budget, new ImageHeader('image/png', 0, 1), 1, null, 'documents.upload.invalid_image');
        $this->assertRejected($budget, new ImageHeader('image/png', 1, 1), 0, null, 'documents.upload.invalid_image');
        $this->assertRejected(new ImageDecodeBudget(5, PHP_INT_MAX), new ImageHeader('image/png', 3, 2), 1, null, 'documents.upload.image_pixels');
    }

    public function testTechnicalBudgetMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('documents.upload.invalid_image_policy');
        new ImageDecodeBudget(1, 0);
    }

    public function testUnknownHeadroomIsNotTreatedAsUnlimited(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('documents.upload.image_memory_unavailable');
        (new ImageDecodeBudget(1, PHP_INT_MAX))->assertFits(new ImageHeader('image/png', 1, 1), 1, -1);
    }

    public static function memoryLimits(): iterable
    {
        yield ['128M', 32 * 1024 * 1024, 96 * 1024 * 1024];
        yield [' 2g ', 1, 2 * 1024 * 1024 * 1024 - 1];
        yield ['64K', 65536, 0];
        yield ['1024', 2048, 0];
        yield ['0', 0, 0];
        yield ['-1', 42, null];
    }

    #[DataProvider('memoryLimits')]
    public function testMemoryHeadroom(string $ini, int $allocated, ?int $expected): void
    {
        self::assertSame($expected, PhpMemoryHeadroom::fromLimit($ini, $allocated));
    }

    public static function invalidLimits(): iterable
    {
        foreach (['', '-2', '128MB', '1.5G', '1e8', '0xFF', '0128M', (string) PHP_INT_MAX.'0', (string) PHP_INT_MAX.'G'] as $limit) {
            yield [$limit];
        }
    }

    #[DataProvider('invalidLimits')]
    public function testInvalidOrOverflowingLimitFailsClosed(string $limit): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('documents.upload.image_memory_unavailable');
        PhpMemoryHeadroom::fromLimit($limit, 0);
    }

    public function testRuntimeLimitCanBeReadWithoutChangingIni(): void
    {
        $before = ini_get('memory_limit');
        $headroom = PhpMemoryHeadroom::current();
        self::assertSame($before, ini_get('memory_limit'));
        if ($before === '-1') {
            self::assertNull($headroom);
        } else {
            self::assertIsInt($headroom);
            self::assertGreaterThanOrEqual(0, $headroom);
        }
    }

    private function assertRejected(ImageDecodeBudget $budget, ImageHeader $header, int $sourceBytes, ?int $headroom, string $key): void
    {
        try {
            $budget->assertFits($header, $sourceBytes, $headroom);
            self::fail('Expected hard resource rejection');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame($key, $exception->getMessage());
        }
    }
}
