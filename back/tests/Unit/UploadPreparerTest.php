<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use SymSvel\Module\Documents\Upload\UploadPreparer;
use SymSvel\Module\Documents\UploadPolicy;

final class UploadPreparerTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLttAAAAABJRU5ErkJggg==';

    public function testServerDetectionIgnoresClientMimeAndExtension(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'documents-');
        $bytes = base64_decode(self::PNG, true);
        file_put_contents($path, $bytes);

        try {
            $upload = new UploadedFile($path, 'photo.exe', 'application/octet-stream', UPLOAD_ERR_OK, true);
            $prepared = (new UploadPreparer())->prepareUpload($upload, new UploadPolicy(1024, ['image/png' => 'png']));
            try {
                self::assertSame('photo.exe', $prepared->originalName);
                self::assertSame('image/png', $prepared->mimeType);
                self::assertSame('png', $prepared->extension);
                self::assertSame(strlen($bytes), $prepared->size);
                self::assertSame(hash('sha256', $bytes), $prepared->sha256);
                self::assertSame($bytes, stream_get_contents($prepared->stream()));
                self::assertSame($bytes, stream_get_contents($prepared->stream()));
            } finally {
                $prepared->close();
            }
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('documents.upload.read_failed');
            $prepared->stream();
        } finally {
            unlink($path);
        }
    }

    public function testExactLimitAndCallerStreamOwnership(): void
    {
        $bytes = str_repeat("Example text.\n", 6000);
        $source = fopen('php://temp', 'w+b');
        fwrite($source, $bytes);
        rewind($source);
        try {
            $prepared = (new UploadPreparer())->prepareStream($source, 'notes.txt', new UploadPolicy(strlen($bytes), ['text/plain' => 'txt']));
            try {
                self::assertSame(strlen($bytes), $prepared->size);
                self::assertSame(hash('sha256', $bytes), $prepared->sha256);
                self::assertSame($bytes, stream_get_contents($prepared->stream()));
            } finally {
                $prepared->close();
            }
            self::assertTrue(is_resource($source));
            rewind($source);
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('documents.upload.too_large');
            (new UploadPreparer())->prepareStream($source, 'notes.txt', new UploadPolicy(strlen($bytes) - 1, ['text/plain' => 'txt']));
        } finally {
            fclose($source);
        }
    }

    public function testRejectsDisallowedMimeDespiteOriginalName(): void
    {
        $source = fopen('php://temp', 'w+b');
        fwrite($source, 'This is not a PDF.');
        rewind($source);
        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('documents.upload.disallowed_type');
            (new UploadPreparer())->prepareStream($source, 'invoice.pdf', new UploadPolicy(1024, ['application/pdf' => 'pdf']));
        } finally {
            fclose($source);
        }
    }

    public function testRejectsFailedHttpUpload(): void
    {
        $upload = new UploadedFile('', 'file.pdf', null, UPLOAD_ERR_INI_SIZE, true);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('documents.upload.invalid_upload');
        (new UploadPreparer())->prepareUpload($upload, new UploadPolicy(1024, ['application/pdf' => 'pdf']));
    }

    #[DataProvider('invalidPolicies')]
    public function testRejectsInvalidPolicy(int $maxBytes, array $types): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('documents.upload.invalid_policy');
        new UploadPolicy($maxBytes, $types);
    }

    public static function invalidPolicies(): iterable
    {
        yield [0, ['image/png' => 'png']];
        yield [10, []];
        yield [10, ['image/*' => 'png']];
        yield [10, ['image/png' => '../php']];
        yield [10, ['image/png' => 'a.php']];
        yield [10, ['image/png' => 'PNG']];
        yield [10, ['image/png' => 3]];
    }
}
