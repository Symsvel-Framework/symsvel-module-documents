<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;

final class StorageUrlResolverTest extends TestCase
{
    public function testBuildsPublicUrlFromRelativeKey(): void
    {
        $resolver = new StorageUrlResolver('https://cdn.example.test/media/');
        self::assertSame('https://cdn.example.test/media/pages/hero.webp', $resolver->publicUrl('pages/hero.webp'));
        self::assertSame('http://localhost:8080/a.pdf', (new StorageUrlResolver('http://localhost:8080'))->publicUrl('a.pdf'));
    }

    #[DataProvider('invalidBases')]
    public function testRejectsInvalidBase(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('documents.storage.invalid_public_url');
        new StorageUrlResolver($url);
    }

    public static function invalidBases(): iterable
    {
        foreach (['', '/media', '//cdn.example.test', 'file:///tmp', 'ftp://example.test', 'https://u:p@example.test', 'https://example.test?a=b', 'https://example.test#fragment', "https://example.test/\n", 'https://example.test/a\b'] as $url) {
            yield [$url];
        }
    }

    public function testRejectsPathTraversal(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('documents.storage.invalid_path');
        (new StorageUrlResolver('https://example.test'))->publicUrl('../private/secret.pdf');
    }
}
